<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Domains\Accounts\Enums\Locale;
use App\Domains\Orders\Models\OrderReason;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A cancel or not-delivered reason as staff edit it: the name in every language.
 *
 * @mixin OrderReason
 */
class OrderReasonResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'name' => collect(Locale::values())
                ->mapWithKeys(fn (string $locale): array => [$locale => $this->getTranslation('name', $locale, false)])
                ->all(),
            'is_active' => $this->is_active,
            'sort_order' => $this->sort_order,
            'orders_count' => $this->whenCounted('cancelledOrders', fn (): int => $this->cancelled_orders_count + $this->not_delivered_orders_count),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
        ];
    }
}
