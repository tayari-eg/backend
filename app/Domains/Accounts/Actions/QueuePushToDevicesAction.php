<?php

namespace App\Domains\Accounts\Actions;

use App\Domains\Accounts\Models\UserDevice;
use App\Domains\Accounts\Models\UserNotification;
use App\Jobs\SendPushToDevice;
use App\Models\User;
use Illuminate\Support\Collection;

class QueuePushToDevicesAction
{
    /**
     * One job per device; a blocked user gets none. With $queue false the jobs are returned without being queued. With
     * $staffRow, the user's inbox row of a staff notification, the jobs wait on the notifications queue and stop when
     * that row is gone.
     *
     * @param  Collection<int, UserDevice>  $devices  the user's devices
     * @param  array<string, string>  $data
     * @return Collection<int, SendPushToDevice>
     */
    public function handle(
        User $user,
        Collection $devices,
        string $title,
        string $body,
        array $data,
        bool $queue = true,
        ?UserNotification $staffRow = null,
    ): Collection {
        if ($user->isBlocked()) {
            return collect();
        }

        $jobs = $devices->toBase()->map(function (UserDevice $device) use ($title, $body, $data, $staffRow): SendPushToDevice {
            $job = new SendPushToDevice($device, $title, $body, $data);

            return $staffRow === null ? $job : $job->forStaffRow($staffRow->id);
        });

        if ($queue) {
            $jobs->each(fn (SendPushToDevice $job) => dispatch($job));
        }

        return $jobs;
    }
}
