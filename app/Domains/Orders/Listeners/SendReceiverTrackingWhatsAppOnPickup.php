<?php

namespace App\Domains\Orders\Listeners;

use App\Domains\Orders\Enums\OrderStatus;
use App\Domains\Orders\Events\OrderStatusChanged;
use App\Jobs\SendReceiverTrackingWhatsApp;

class SendReceiverTrackingWhatsAppOnPickup
{
    public function handle(OrderStatusChanged $event): void
    {
        if ($event->to === OrderStatus::PickedUp) {
            SendReceiverTrackingWhatsApp::dispatch($event->order->id);
        }
    }
}
