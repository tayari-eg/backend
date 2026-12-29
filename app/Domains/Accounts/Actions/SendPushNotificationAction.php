<?php

namespace App\Domains\Accounts\Actions;

use App\Domains\Accounts\Enums\Locale;
use App\Jobs\SendPushToDevice;
use App\Models\User;
use Closure;
use Illuminate\Support\Collection;

class SendPushNotificationAction
{
    public function __construct(
        private StoreUserNotificationAction $storeNotification,
        private QueuePushToDevicesAction $queuePush,
    ) {}

    /**
     * Saves one inbox row in every language, then sends to every device of the user, in the user's locale. The data
     * always carries the type, notification_id when a row was saved, and every value is a string. A blocked user gets
     * the row but no push.
     * With $store false nothing is saved. With $queue false the jobs are returned without being queued, for the caller
     * to run now (push:test --now).
     *
     * @param  array<string, string|int>|Closure(string): array<string, string|int>  $replace  a closure gets the locale, for values that are translated themselves
     * @param  array<string, string|int>  $data
     * @return Collection<int, SendPushToDevice>
     */
    public function handle(
        User $user,
        string $type,
        string $titleKey,
        string $bodyKey,
        array|Closure $replace = [],
        array $data = [],
        bool $queue = true,
        bool $store = true,
    ): Collection {
        $title = $body = [];

        foreach (Locale::values() as $locale) {
            $replacements = $replace instanceof Closure ? $replace($locale) : $replace;
            $title[$locale] = __($titleKey, $replacements, $locale);
            $body[$locale] = __($bodyKey, $replacements, $locale);
        }

        $data = array_map(strval(...), $data);
        $notification = $store ? $this->storeNotification->handle($user, $type, $title, $body, $data) : null;

        $pushData = ['type' => $type] + $data;

        if ($notification !== null) {
            $pushData['notification_id'] = (string) $notification->id;
        }

        $locale = $user->locale->value;

        return $this->queuePush->handle($user, $user->devices()->get(), $title[$locale], $body[$locale], $pushData, $queue);
    }
}
