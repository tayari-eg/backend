<?php

namespace App\Domains\Orders\Actions;

use App\Domains\Orders\Enums\OrderReasonType;
use App\Domains\Orders\Models\OrderReason;

class CreateOrderReasonAction
{
    /**
     * A reason without a sort order goes to the end of its type's list.
     *
     * @param  array{ar: string, en: string}  $name
     */
    public function handle(OrderReasonType $type, array $name, bool $isActive, ?int $sortOrder): OrderReason
    {
        return OrderReason::query()->create([
            'type' => $type,
            'name' => $name,
            'is_active' => $isActive,
            'sort_order' => $sortOrder ?? (int) OrderReason::query()->ofType($type)->max('sort_order') + 1,
        ]);
    }
}
