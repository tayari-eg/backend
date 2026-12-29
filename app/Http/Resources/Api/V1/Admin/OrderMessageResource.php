<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Domains\Orders\Models\OrderMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A chat message as staff see it, with the sender's name (the business name for a business).
 *
 * @mixin OrderMessage
 */
class OrderMessageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'side' => $this->sender_side,
            'sender_name' => $this->senderDisplayName(),
            'body' => $this->body,
            // When the other side read it.
            'read_at' => $this->read_at?->toIso8601ZuluString(),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
        ];
    }
}
