<?php

namespace App\Domains\Accounts\Actions;

use App\Domains\Accounts\Enums\NotificationAudience;
use App\Domains\Accounts\Models\StaffNotification;
use App\Jobs\SendStaffNotificationChunk;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class CreateStaffNotificationAction
{
    /**
     * Saves the notification and queues the send. The same idempotency key from the same staff member returns the
     * notification it already created (wasRecentlyCreated is false), even for two clicks racing each other. If that one is
     * not fully sent, its send is queued again: it goes on where it stopped, so nobody gets it twice.
     *
     * @param  int|null  $userId  the recipient, only for the "user" audience
     * @param  array{ar: string, en: string}  $title
     * @param  array{ar: string, en: string}  $body
     */
    public function handle(User $staff, string $idempotencyKey, NotificationAudience $audience, ?int $userId, array $title, array $body): StaffNotification
    {
        $existing = $this->existing($staff, $idempotencyKey);

        if ($existing !== null) {
            return $this->resumeUnlessSent($existing);
        }

        try {
            return DB::transaction(function () use ($staff, $idempotencyKey, $audience, $userId, $title, $body): StaffNotification {
                $notification = new StaffNotification(['title' => $title, 'body' => $body]);
                $notification->forceFill([
                    'created_by' => $staff->id,
                    'idempotency_key' => $idempotencyKey,
                    'audience' => $audience,
                    'user_id' => $userId,
                ])->save();

                // The highest id now, so users who join while it is being sent don't get it.
                SendStaffNotificationChunk::dispatch($notification->id, (int) User::query()->max('id'))->afterCommit();

                return $notification;
            });
        } catch (UniqueConstraintViolationException $exception) {
            // Caught outside the transaction: PostgreSQL aborts a transaction after a failed insert.
            return $this->resumeUnlessSent($this->existing($staff, $idempotencyKey) ?? throw $exception);
        }
    }

    /**
     * The first job may be lost to a crash right after the commit, or the send may have stopped halfway.
     */
    private function resumeUnlessSent(StaffNotification $notification): StaffNotification
    {
        if ($notification->sent_at === null) {
            // The highest id at creation is not stored, so users who joined later are told apart by created_at.
            $maxUserId = (int) User::query()->where('created_at', '<=', $notification->created_at)->max('id');

            SendStaffNotificationChunk::dispatch($notification->id, $maxUserId)->afterCommit();
        }

        return $notification;
    }

    protected function existing(User $staff, string $idempotencyKey): ?StaffNotification
    {
        return StaffNotification::query()->where('created_by', $staff->id)->where('idempotency_key', $idempotencyKey)->first();
    }
}
