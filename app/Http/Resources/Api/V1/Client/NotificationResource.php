<?php

namespace App\Http\Resources\Api\V1\Client;

use App\Domains\Accounts\Models\UserNotification;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the user's inbox, in the request language.
 *
 * @mixin UserNotification
 */
class NotificationResource extends JsonResource
{
    /**
     * Laravel leaves out the outer "data" key when the resource has a "data" field itself.
     */
    public static bool $forceWrapping = true;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $text = $this->textSource();

        return [
            'id' => $this->id,
            'type' => $this->type,
            'title' => $text->title,
            'body' => $text->body,
            // An object even when empty, never a JSON list.
            'data' => (object) ($this->data ?? []),
            'read_at' => $this->read_at?->toIso8601ZuluString(),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
        ];
    }
}
