<?php

namespace App\Domains\Accounts\Actions;

use App\Domains\Accounts\Models\UserNotification;

class DeleteUserNotificationAction
{
    /**
     * Removes the row from its user's inbox only; the staff notification it came from stays.
     */
    public function handle(UserNotification $notification): void
    {
        $notification->delete();
    }
}
