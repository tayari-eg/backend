<?php

namespace App\Domains\Orders\Actions;

use App\Domains\Orders\Models\Order;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class FindOrderForTrackingAction
{
    /**
     * The order a receiver looks up with its code and the last four digits of their phone: an active order, or one that
     * ended within the lookup days. Every miss is the same error, so a wrong code can't be told from wrong digits.
     *
     * @throws ModelNotFoundException<Order>
     */
    public function handle(string $code, #[\SensitiveParameter] string $phoneLastFour): Order
    {
        $order = Order::query()->where('code', $code)->first();

        if ($order === null
            || $order->tracking_token === null
            || ! hash_equals(substr($order->receiver_phone, -4), $phoneLastFour)
            || ! $this->canStillBeLookedUp($order)) {
            throw (new ModelNotFoundException)->setModel(Order::class);
        }

        return $order;
    }

    private function canStillBeLookedUp(Order $order): bool
    {
        if ($order->status->isActive()) {
            return true;
        }

        $endedAt = $order->delivered_at ?? $order->not_delivered_at ?? $order->cancelled_at ?? $order->updated_at;

        return $endedAt !== null && $endedAt->greaterThanOrEqualTo(now()->subDays(config()->integer('tayari.tracking.lookup_days_after_end')));
    }
}
