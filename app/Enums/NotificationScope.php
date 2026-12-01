<?php

namespace App\Enums;

use App\Enums\Concerns\HasEnumValues;

/**
 * SOL-0030: how far a personal status, priority or comment rule reaches.
 * Mine = tasks the user is involved in (Task::involvedUserIds()). All =
 * every task they can see, which only super admins, owners and management
 * in the task's company may choose; anyone else is treated as Mine (see
 * NotificationSettingsResolver). Not used by task_assigned, which is
 * always "me", nor by team rules.
 */
enum NotificationScope: string
{
    use HasEnumValues;

    case Mine = 'mine';
    case All = 'all';

    public function label(): string
    {
        return match ($this) {
            self::Mine => 'My tasks',
            self::All => 'All tasks I can see',
        };
    }
}
