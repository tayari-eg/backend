<?php

namespace App\Domains\Accounts\Actions;

use App\Domains\Accounts\Models\StaffNotification;
use App\Domains\Accounts\Models\UserNotification;
use App\Jobs\SendStaffNotificationChunk;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class SendStaffNotificationChunkAction
{
    /**
     * A deadlock (e.g. with a user being deleted) is tried again.
     */
    private const int MAX_ATTEMPTS = 3;

    public function __construct(private QueuePushToDevicesAction $queuePush) {}

    /**
     * Gives the next users of the audience, up to $maxUserId, their inbox rows, queues the next chunk, then the pushes.
     * The rows and last_user_id are saved together, so running it again goes on after the last saved chunk: nobody gets
     * a second row or push, and a row the user deleted never comes back. Pushes lost to a crash are not sent again.
     */
    public function handle(int $staffNotificationId, int $maxUserId): void
    {
        $sent = DB::transaction(fn (): ?array => $this->storeRows($staffNotificationId, $maxUserId), self::MAX_ATTEMPTS);

        if ($sent === null) {
            return;
        }

        [$notification, $users, $rows] = $sent;

        // Before the pushes, so every inbox is filled before the slow pushes start.
        if ($notification->sent_at === null) {
            SendStaffNotificationChunk::dispatch($staffNotificationId, $maxUserId);
        }

        $users->load('devices');

        foreach ($users as $user) {
            $locale = $user->locale->value;
            $row = $rows[$user->id];

            $this->queuePush->handle(
                $user,
                $user->devices,
                $notification->getTranslation('title', $locale),
                $notification->getTranslation('body', $locale),
                ['type' => StaffNotification::TYPE, 'notification_id' => (string) $row->id],
                staffRow: $row,
            );
        }
    }

    /**
     * @return array{StaffNotification, Collection<int, User>, Collection<int, UserNotification>}|null null when the notification was deleted or is already sent; the rows are keyed by user id
     */
    private function storeRows(int $staffNotificationId, int $maxUserId): ?array
    {
        $notification = StaffNotification::query()->lockForUpdate()->find($staffNotificationId);

        if ($notification === null || $notification->sent_at !== null) {
            return null;
        }

        $chunkSize = config()->integer('tayari.notifications.chunk_size');
        $users = $notification->recipients()
            ->where('id', '>', $notification->last_user_id)
            ->where('id', '<=', $maxUserId)
            ->orderBy('id')
            ->limit($chunkSize)
            ->get();
        $now = now();

        UserNotification::query()->insert($users->map(fn (User $user): array => [
            'user_id' => $user->id,
            'staff_notification_id' => $notification->id,
            'type' => StaffNotification::TYPE,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all());

        $notification->forceFill([
            'recipients_count' => $notification->recipients_count + $users->count(),
            'last_user_id' => $users->last()->id ?? $notification->last_user_id,
            'sent_at' => $users->count() < $chunkSize ? $now : null,
        ])->save();

        $rows = UserNotification::query()
            ->where('staff_notification_id', $notification->id)
            ->whereIn('user_id', $users->modelKeys())
            ->get()
            ->keyBy('user_id');

        return [$notification, $users, $rows];
    }
}
