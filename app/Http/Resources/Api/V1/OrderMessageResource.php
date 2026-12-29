<?php

namespace App\Http\Resources\Api\V1;

use App\Domains\Orders\Models\OrderMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A chat message as the business and the tayar of the order see it.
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
            'is_mine' => $this->sender_id === $request->user()?->id,
            'body' => $this->body,
            // When the other side read it.
            'read_at' => $this->read_at?->toIso8601ZuluString(),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
        ];
    }
}
