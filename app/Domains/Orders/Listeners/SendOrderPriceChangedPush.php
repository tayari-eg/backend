<?php

namespace App\Domains\Orders\Listeners;

use App\Domains\Accounts\Actions\SendPushNotificationAction;
use App\Domains\Orders\Enums\OrderPushType;
use App\Domains\Orders\Events\OrderUpdated;
use Brick\Math\BigDecimal;

class SendOrderPriceChangedPush
{
    public function __construct(private SendPushNotificationAction $sendPush) {}

    /**
     * The sender learns when a staff edit changed the shipping fee.
     */
    public function handle(OrderUpdated $event): void
    {
        $order = $event->order->loadMissing('sender');

        if (BigDecimal::of($order->shipping_fee)->isEqualTo($event->previousShippingFee)) {
            return;
        }

        $type = OrderPushType::OrderPriceChanged;

        $this->sendPush->handle(
            $order->sender,
            $type->value,
            $type->titleKey(),
            $type->bodyKey(),
            ['code' => $order->code, 'old' => $event->previousShippingFee, 'new' => $order->shipping_fee],
            ['order_id' => $order->id],
        );
    }
}
