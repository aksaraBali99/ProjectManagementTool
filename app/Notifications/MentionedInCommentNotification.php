<?php

namespace App\Notifications;

use App\Models\Task;
use App\Models\User;
use Illuminate\Notifications\Notification;

/**
 * Fired directly per mentioned user from CommentController — unlike the
 * AuditEventNotifier-driven notifications, an @mention is a direct address
 * to a specific person, not a broadcast event gated by the recipient's own
 * NotificationSetting rules, so it always goes out. In-app only (no mail
 * queue), matching AuditEventDatabaseNotification's reasoning: writing one
 * row is fast/local, nothing here needs queuing.
 */
class MentionedInCommentNotification extends Notification
{
    /**
     * $actor is whoever mentioned them. SOL-0030: their name is stored as
     * of now on purpose, so a later rename doesn't rewrite old
     * notifications. $preview is the comment's short preview
     * (AuditLog::commentPreview()): a mentioned user gets this instead of
     * "Comment added", so it carries the comment's text too.
     */
    public function __construct(
        public readonly Task $task,
        public readonly ?User $actor,
        public readonly string $preview,
    ) {}

    public function via($notifiable): array
    {
        return ['database'];
    }

    public function toDatabase($notifiable): array
    {
        $actorName = $this->actor?->name ?? 'Someone';

        return [
            'task_id' => $this->task->id,
            'actor_id' => $this->actor?->id,
            'actor_name' => $actorName,
            // task #118 phase 4: the code outside the quotes, the title in
            // them; SOL-0030: then the comment's preview. 'Budi Santoso
            // mentioned you in task BGS-0012 "Fix invoice PDF layout":
            // Please check the totals...' ($task->code loads the company
            // if needed.)
            'message' => $actorName.' mentioned you in task '.($this->task->code === null ? '' : $this->task->code.' ').'"'.$this->task->title.'": '.$this->preview,
            'link' => route('tasks.edit', $this->task->id),
        ];
    }
}
