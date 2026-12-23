<?php

namespace App\Domains\Orders\Actions;

use App\Domains\Orders\Models\OrderReason;

class ActivateOrderReasonAction
{
    public function handle(OrderReason $reason): OrderReason
    {
        $reason->forceFill(['is_active' => true])->save();

        return $reason;
    }
}
