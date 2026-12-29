<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Domains\Accounts\Enums\Locale;
use App\Domains\Accounts\Models\StaffNotification;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A notification as staff see it: the text in every language. Reads the creator and user relations.
 *
 * @mixin StaffNotification
 */
class StaffNotificationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'audience' => $this->audience,
            'user' => $this->user === null ? null : ['id' => $this->user->id, 'name' => $this->user->name],
            'title' => $this->inEveryLanguage('title'),
            'body' => $this->inEveryLanguage('body'),
            'recipients_count' => $this->recipients_count,
            'sent_at' => $this->sent_at?->toIso8601ZuluString(),
            'created_by' => ['id' => $this->creator->id, 'name' => $this->creator->name],
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function inEveryLanguage(string $field): array
    {
        return collect(Locale::values())
            ->mapWithKeys(fn (string $locale): array => [$locale => $this->getTranslation($field, $locale, false)])
            ->all();
    }
}
