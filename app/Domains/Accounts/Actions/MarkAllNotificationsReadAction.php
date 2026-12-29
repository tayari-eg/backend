<?php

namespace App\Domains\Accounts\Actions;

use App\Models\User;

class MarkAllNotificationsReadAction
{
    public function handle(User $user): void
    {
        $user->inboxNotifications()->unread()->update(['read_at' => now()]);
    }
}
