<?php

namespace App\Domains\Accounts\Policies;

use App\Domains\Accounts\Models\UserNotification;
use App\Models\User;

class UserNotificationPolicy
{
    public function view(User $user, UserNotification $notification): bool
    {
        return $notification->user_id === $user->id;
    }

    public function update(User $user, UserNotification $notification): bool
    {
        return $notification->user_id === $user->id;
    }

    public function delete(User $user, UserNotification $notification): bool
    {
        return $notification->user_id === $user->id;
    }
}
