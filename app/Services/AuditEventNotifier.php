<?php

namespace App\Services;

use App\Enums\NotificationChannel;
use App\Enums\NotificationEventType;
use App\Models\AuditLog;
use App\Models\Comment;
use App\Models\NotificationSetting;
use App\Models\Subtask;
use App\Models\Task;
use App\Models\User;
use App\Notifications\AuditEventDatabaseNotification;
use App\Notifications\AuditEventMailNotification;
use Illuminate\Support\Facades\Gate;

/**
 * Turns an already-written AuditLog row into notification deliveries —
 * called from the same Observers that wrote it (Part A), so there's one
 * "did something notification-worthy happen" detection, not a duplicate
 * one living separately from the audit trail.
 *
 * All precedence/de-duplication logic (personal vs. admin rules,
 * collapsing overlapping admin rules) lives in NotificationSettingsResolver
 * — this class only enumerates who's even worth asking about, then fires
 * whatever channels the resolver says to.
 */
class AuditEventNotifier
{
    public function __construct(private readonly NotificationSettingsResolver $resolver) {}

    public function notify(AuditLog $auditLog): void
    {
        $eventType = $this->matchEventType($auditLog);

        if (! $eventType) {
            return;
        }

        $task = $this->taskFor($auditLog);

        if (! $task) {
            return;
        }

        // The actor's name goes into every message ("... by Budi Santoso"),
        // so the user is loaded once here rather than once per recipient.
        $auditLog->loadMissing('user');

        // Nobody is told about their own change, whatever the event type or
        // whichever rule (personal or team) would otherwise include them.
        // This also covers self-assignment: task_assigned only ever
        // reaches the new assignee (see NotificationSettingsResolver), so
        // when the new assignee made the change, no one is left.
        $actorId = (int) $auditLog->user_id;
        $candidateIds = array_filter(
            $this->candidateUserIds($eventType, $auditLog),
            fn (int $userId) => $userId !== $actorId,
        );

        $comment = $auditLog->entity_type === 'comment' ? Comment::find($auditLog->entity_id) : null;

        $recipients = $candidateIds === [] ? collect() : User::whereIn('id', $candidateIds)->get()
            ->filter(fn (User $user) => $this->canSee($user, $task, $comment));

        // Who the task's personal rules are limited to (SOL-0030, "my
        // tasks"), worked out once for every recipient, and only when
        // someone is left to ask about. task_assigned doesn't use it (it
        // only ever reaches the new assignee), so it's skipped there.
        $involvedUserIds = $recipients->isEmpty() || $eventType === NotificationEventType::TaskAssigned
            ? []
            : $task->involvedUserIds();

        foreach ($recipients as $user) {
            $channels = $this->resolver->resolveChannels($user, $eventType, $auditLog, $involvedUserIds);

            if (in_array(NotificationChannel::InApp->value, $channels, true)) {
                $user->notify(new AuditEventDatabaseNotification($auditLog, $eventType->messageLabel()));
            }

            if (in_array(NotificationChannel::Email->value, $channels, true)) {
                $user->notify(new AuditEventMailNotification($auditLog, $eventType->messageLabel()));
            }
        }
    }

    /**
     * SOL-0030: whether this person could open what the notification is
     * about, whatever rule (personal or team) included them. Asks the real
     * policies rather than re-deriving them:
     *
     * - The task's company must be one they can see: a deactivated company
     *   drops out of visibleOrganizationIds() for everyone but owners and
     *   super admins. TaskPolicy::view() doesn't check this, but opening
     *   the task does (the organization scope on Task), so it's checked
     *   here too.
     * - TaskPolicy::view(): view_tasks in the task's company, owner/super
     *   admin/management, department access, assignee or subtask assignee,
     *   or a client's own project.
     * - For a comment, CommentPolicy::view() as well (view_comments), since
     *   the notification carries the comment's text.
     *
     * hasDepartmentAccess() and isClientOnProject() inside the policy also
     * filter by the signed-in user's companies. That's the person who made
     * the change, who can always see the task's company, so the answer is
     * the recipient's own; and the first check above covers the company
     * from the recipient's side even with no one signed in.
     *
     * Checked when the event happens: the queued email is still sent if the
     * person loses access before it goes out.
     */
    private function canSee(User $user, Task $task, ?Comment $comment): bool
    {
        if (! $user->hasGlobalRole() && ! in_array($task->organization_id, $user->visibleOrganizationIds(), true)) {
            return false;
        }

        $gate = Gate::forUser($user);

        if (! $gate->allows('view', $task)) {
            return false;
        }

        return $comment === null || $gate->allows('view', $comment);
    }

    /**
     * The task an audit row is about: the task itself, or the task of the
     * subtask or comment. Null when it can't be found, and then nobody is
     * notified; every action that maps to an event type is written while
     * its row still exists. Looked up without the organization scope,
     * which depends on whoever is signed in, and including deactivated
     * tasks (comments on them still notify). Who may see it is decided
     * per recipient in notify().
     */
    private function taskFor(AuditLog $auditLog): ?Task
    {
        $taskId = match ($auditLog->entity_type) {
            'task' => $auditLog->entity_id,
            'subtask' => Subtask::whereKey($auditLog->entity_id)->value('task_id'),
            'comment' => Comment::whereKey($auditLog->entity_id)->value('task_id'),
            default => null,
        };

        if ($taskId === null) {
            return null;
        }

        return Task::withoutGlobalScope('organization')->withTrashed()->find($taskId);
    }

    private function matchEventType(AuditLog $auditLog): ?NotificationEventType
    {
        foreach (NotificationEventType::cases() as $eventType) {
            if (in_array($auditLog->action, $eventType->matchingAuditActions(), true)) {
                return $eventType;
            }
        }

        return null;
    }

    /**
     * Everyone worth asking the resolver about for this event: anyone with
     * a personal rule for it (any channel, active or not — an inactive
     * one still needs to reach the resolver so it can correctly block a
     * matching admin rule instead of silently falling through it), plus
     * anyone targeted by an active admin broadcast rule. The resolver
     * re-derives the actual precedence answer per user independently of
     * how they ended up in this set.
     *
     * @return list<int>
     */
    private function candidateUserIds(NotificationEventType $eventType, AuditLog $auditLog): array
    {
        $ids = NotificationSetting::where('event_type', $eventType->value)
            ->whereNull('recipients')
            ->pluck('owner_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $adminRows = NotificationSetting::where('event_type', $eventType->value)
            ->where('is_active', true)
            ->whereNotNull('recipients')
            ->get();

        foreach ($adminRows as $row) {
            if (($row->recipients['type'] ?? null) === 'users') {
                foreach ($row->recipients['ids'] ?? [] as $id) {
                    $ids[] = (int) $id;
                }
            } elseif (($row->recipients['type'] ?? null) === 'role') {
                $roleUserIds = User::whereHas(
                    'orgMemberships',
                    fn ($query) => $query->where('organization_id', $auditLog->organization_id)
                        ->whereHas('role', fn ($roleQuery) => $roleQuery->where('slug', $row->recipients['role']))
                )->pluck('id');

                foreach ($roleUserIds as $id) {
                    $ids[] = (int) $id;
                }
            } elseif (($row->recipients['type'] ?? null) === 'all') {
                // Only meaningful for task_assigned (the only event type
                // that offers this recipient type — see
                // NotificationSettingsController::storeRule()) — "all"
                // resolves to just the actual new assignee, so there's no
                // need to enumerate every org member as a candidate only
                // to have resolveChannels() filter them back out.
                $newAssigneeId = $this->resolver->newAssigneeId($auditLog);

                if ($newAssigneeId !== null) {
                    $ids[] = $newAssigneeId;
                }
            }
        }

        return array_values(array_unique($ids));
    }
}
