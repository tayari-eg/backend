<?php

namespace App\Domains\Orders\Actions;

use App\Domains\Orders\Models\OrderReason;

class DeactivateOrderReasonAction
{
    /**
     * Past orders keep the reason; it can only no longer be picked.
     */
    public function handle(OrderReason $reason): OrderReason
    {
        $reason->forceFill(['is_active' => false])->save();

        return $reason;
    }
}
