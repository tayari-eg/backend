<?php

namespace App\Domains\Orders\Actions;

use App\Domains\Orders\Models\OrderReason;

class UpdateOrderReasonAction
{
    /**
     * The type never changes: orders already use the reason for it.
     *
     * @param  array{name?: array{ar: string, en: string}, is_active?: bool, sort_order?: int}  $attributes
     */
    public function handle(OrderReason $reason, array $attributes): OrderReason
    {
        $reason->update($attributes);

        return $reason;
    }
}
