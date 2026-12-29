<?php

namespace App\Domains\Accounts\Actions;

use App\Domains\Accounts\Models\UserNotification;

class MarkNotificationUnreadAction
{
    public function handle(UserNotification $notification): UserNotification
    {
        UserNotification::query()->whereKey($notification->id)->whereNotNull('read_at')->update(['read_at' => null]);

        return $notification->refresh();
    }
}
