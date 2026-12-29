<?php

namespace App\Domains\Accounts\Actions;

use App\Domains\Accounts\Models\StaffNotification;

class DeleteStaffNotificationAction
{
    /**
     * The foreign key removes it from every inbox. Chunk and push jobs still waiting find no row and stop.
     */
    public function handle(StaffNotification $notification): void
    {
        $notification->delete();
    }
}
