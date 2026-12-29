<?php

namespace App\Domains\Accounts\Actions;

use App\Domains\Accounts\Models\UserNotification;
use App\Models\User;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use Throwable;

class StoreUserNotificationAction
{
    /**
     * Saves one inbox row. A failure is reported and returns null, so it never fails the order or wallet action that
     * notifies.
     *
     * @param  array<string, string>  $title  by locale
     * @param  array<string, string>  $body  by locale
     * @param  array<string, string>  $data
     */
    public function handle(User $user, string $type, array $title, array $body, array $data): ?UserNotification
    {
        try {
            // Inside an open transaction this is a savepoint: PostgreSQL aborts the whole transaction otherwise.
            return DB::transaction(fn (): UserNotification => UserNotification::query()->create([
                'user_id' => $user->id,
                'type' => $type,
                'title' => $title,
                'body' => $body,
                'data' => $data,
            ]));
        } catch (DeadlockException $exception) {
            // Only thrown inside a caller's transaction, which the database has already rolled back: it must not go on.
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }
}
