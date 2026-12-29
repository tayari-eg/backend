<?php

namespace App\Domains\Accounts\Actions;

use App\Domains\Accounts\Models\UserNotification;

class MarkNotificationReadAction
{
    /**
     * Marking a read notification again keeps the first read_at.
     */
    public function handle(UserNotification $notification): UserNotification
    {
        UserNotification::query()->whereKey($notification->id)->unread()->update(['read_at' => now()]);

        return $notification->refresh();
    }
}
