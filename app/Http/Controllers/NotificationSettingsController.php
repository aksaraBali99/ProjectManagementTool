<?php

namespace App\Http\Controllers;

use App\Enums\NotificationChannel;
use App\Enums\NotificationEventType;
use App\Enums\NotificationScope;
use App\Models\NotificationSetting;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class NotificationSettingsController extends Controller
{
    public function index(): View
    {
        $user = auth()->user();

        $mine = NotificationSetting::where('owner_id', $user->id)->whereNull('recipients')->get()
            ->keyBy(fn (NotificationSetting $setting) => $setting->event_type->value.':'.$setting->channel->value);

        $canManageOthers = $user->hasPermission('manage_settings');

        $rules = $canManageOthers
            ? NotificationSetting::whereNotNull('recipients')->with('owner')->orderByDesc('id')->get()
            : collect();

        return view('notification-settings.index', [
            'eventTypes' => NotificationEventType::cases(),
            'channels' => NotificationChannel::cases(),
            'mine' => $mine,
            // SOL-0030: who is offered "All tasks I can see" for a personal rule.
            'canChooseScope' => $user->isManagementOrAboveAnywhere(),
            'scopes' => NotificationScope::cases(),
            'canManageOthers' => $canManageOthers,
            'rules' => $rules,
            'users' => $canManageOthers ? User::orderBy('name')->get(['id', 'name']) : collect(),
            'roles' => $canManageOthers ? Role::whereIn('slug', [Role::MANAGEMENT, Role::STAFF, Role::CLIENT])->get() : collect(),
        ]);
    }

    /**
     * The personal-preferences grid: one checkbox per (event type, channel)
     * pair, always scoped to the current user — there's no owner_id input
     * in this request at all, so there's no way to target anyone else
     * through this endpoint by construction, not just by policy.
     */
    public function updateMine(Request $request): RedirectResponse
    {
        $user = auth()->user();
        $enabled = $request->input('preferences', []);

        $request->validate([
            'scope' => ['nullable', 'array'],
            'scope.*' => [Rule::in(NotificationScope::values())],
        ]);

        // SOL-0030: only super admins, owners and management may widen a
        // personal rule to "All tasks I can see"; anyone else is saved as
        // "My tasks", whatever they sent.
        $canChooseScope = $user->isManagementOrAboveAnywhere();

        foreach (NotificationEventType::cases() as $eventType) {
            $existingRows = NotificationSetting::where('owner_id', $user->id)
                ->where('event_type', $eventType->value)
                ->whereNull('recipients')
                ->get()
                ->keyBy(fn (NotificationSetting $setting) => $setting->channel->value);

            $scope = $this->scopeToSave($request, $eventType, $canChooseScope, $existingRows);

            foreach (NotificationChannel::cases() as $channel) {
                $isActive = ! empty($enabled[$eventType->value][$channel->value]);

                $setting = $existingRows->get($channel->value);

                if ($setting) {
                    $setting->update(['is_active' => $isActive, 'scope' => $scope]);
                } else {
                    NotificationSetting::create([
                        'owner_id' => $user->id,
                        'event_type' => $eventType->value,
                        'channel' => $channel->value,
                        'scope' => $scope,
                        'recipients' => null,
                        'is_active' => $isActive,
                    ]);
                }
            }
        }

        return redirect()->route('notification-settings.index')->with('status', 'Your notification preferences were saved.');
    }

    /**
     * SOL-0030: the scope to store for one event's personal rows. "Task
     * assigned to me" and anyone who isn't super admin, owner or
     * management somewhere: always "My tasks". Otherwise what was sent;
     * when nothing was sent for the event, the scope it already has, so a
     * save without the Scope field doesn't quietly reset "All tasks I can
     * see".
     *
     * @param  Collection<string, NotificationSetting>  $existingRows
     */
    private function scopeToSave(Request $request, NotificationEventType $eventType, bool $canChooseScope, Collection $existingRows): NotificationScope
    {
        if (! $canChooseScope || $eventType === NotificationEventType::TaskAssigned) {
            return NotificationScope::Mine;
        }

        $sent = NotificationScope::tryFrom((string) $request->input("scope.{$eventType->value}"));

        if ($sent) {
            return $sent;
        }

        return $existingRows->contains(fn (NotificationSetting $row) => $row->scope === NotificationScope::All)
            ? NotificationScope::All
            : NotificationScope::Mine;
    }

    /**
     * task_assigned has no "who receives it" choice to make — delivery is
     * always narrowed to whichever user actually ends up as the new
     * assignee (see NotificationSettingsResolver), so picking specific
     * users or a role here would only pointlessly restrict which
     * assignees are eligible for the default. A rule for this event is
     * just an org-wide on/off switch, recipients = {"type": "all"}.
     */
    public function storeRule(Request $request): RedirectResponse
    {
        $eventType = $request->input('event_type');

        if ($eventType === NotificationEventType::TaskAssigned->value) {
            $data = $request->validate([
                'event_type' => ['required', 'in:'.NotificationEventType::TaskAssigned->value],
                'channel' => ['required', 'in:'.implode(',', NotificationChannel::values())],
            ]);

            $recipients = ['type' => 'all'];
        } else {
            $data = $request->validate([
                'event_type' => ['required', 'in:'.implode(',', NotificationEventType::values())],
                'channel' => ['required', 'in:'.implode(',', NotificationChannel::values())],
                'recipient_type' => ['required', 'in:users,role'],
                'user_ids' => ['required_if:recipient_type,users', 'array'],
                'user_ids.*' => ['integer', 'exists:users,id'],
                'role' => ['required_if:recipient_type,role', 'in:'.implode(',', [Role::MANAGEMENT, Role::STAFF, Role::CLIENT])],
            ], [
                'user_ids.required_if' => 'Please select a user when the recipient type is users.',
                'role.required_if' => 'Please select a role when the recipient type is role.',
            ]);

            $recipients = $data['recipient_type'] === 'users'
                ? ['type' => 'users', 'ids' => array_map('intval', $data['user_ids'])]
                : ['type' => 'role', 'role' => $data['role']];
        }

        Gate::authorize('create', [NotificationSetting::class, $recipients]);

        $duplicate = NotificationSetting::where('event_type', $data['event_type'])
            ->where('channel', $data['channel'])
            ->whereNotNull('recipients')
            ->get()
            ->contains(fn (NotificationSetting $existing) => NotificationSetting::recipientsEqual($existing->recipients, $recipients));

        if ($duplicate) {
            return back()->withInput()->withErrors([
                'duplicate' => 'A rule for this event, channel, and recipient(s) already exists — toggle or edit the existing one instead.',
            ]);
        }

        NotificationSetting::create([
            'owner_id' => auth()->id(),
            'event_type' => $data['event_type'],
            'channel' => $data['channel'],
            'recipients' => $recipients,
            'is_active' => true,
        ]);

        return redirect()->route('notification-settings.index')->with('status', 'Notification rule created.');
    }

    public function toggleRule(NotificationSetting $notificationSetting): RedirectResponse
    {
        Gate::authorize('update', $notificationSetting);

        $notificationSetting->update(['is_active' => ! $notificationSetting->is_active]);

        return redirect()->route('notification-settings.index')->with('status', 'Notification rule updated.');
    }

    public function destroyRule(NotificationSetting $notificationSetting): RedirectResponse
    {
        Gate::authorize('delete', $notificationSetting);

        $notificationSetting->delete();

        return redirect()->route('notification-settings.index')->with('status', 'Notification rule deleted.');
    }
}
