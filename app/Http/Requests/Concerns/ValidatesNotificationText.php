<?php

namespace App\Http\Requests\Concerns;

use App\Domains\Accounts\Enums\Locale;

trait ValidatesNotificationText
{
    /**
     * The title and body, each in every language. The limits keep the text readable on a phone and far below FCM's
     * 4096 bytes per message.
     *
     * @return array<string, list<string>>
     */
    protected function notificationTextRules(string $presence): array
    {
        $rules = [];

        foreach (['title' => 100, 'body' => 500] as $field => $maxLength) {
            $rules[$field] = [$presence, 'array:'.implode(',', Locale::values())];

            foreach (Locale::values() as $locale) {
                $rules["{$field}.{$locale}"] = ["required_with:{$field}", 'string', "max:{$maxLength}"];
            }
        }

        return $rules;
    }
}
