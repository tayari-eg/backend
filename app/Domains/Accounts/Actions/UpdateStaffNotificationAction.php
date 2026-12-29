<?php

namespace App\Domains\Accounts\Actions;

use App\Domains\Accounts\Models\StaffNotification;

class UpdateStaffNotificationAction
{
    /**
     * Changes the text every recipient sees in the inbox. Nothing is pushed again and read notifications stay read.
     *
     * @param  array{title?: array{ar: string, en: string}, body?: array{ar: string, en: string}}  $attributes
     */
    public function handle(StaffNotification $notification, array $attributes): StaffNotification
    {
        $notification->update($attributes);

        return $notification;
    }
}
