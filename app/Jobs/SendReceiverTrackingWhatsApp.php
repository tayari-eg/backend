<?php

namespace App\Jobs;

use App\Contracts\WhatsAppSender;
use App\Domains\Accounts\Data\PhoneNumber;
use App\Domains\Accounts\Enums\Locale;
use App\Domains\Orders\Models\Order;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends the receiver the order code and the tracking link on WhatsApp, once per order. Apart from SendReceiverCodes on
 * purpose: a retry here must never make new codes.
 */
class SendReceiverTrackingWhatsApp implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [10, 60];

    public function __construct(public int $orderId) {}

    public function handle(WhatsAppSender $whatsAppSender): void
    {
        $order = Order::query()->with(['sender.businessProfile', 'receiverUser'])->find($this->orderId);

        if ($order === null || ! $order->status->hasReceiverCodes() || $order->whatsapp_sent_at !== null) {
            return;
        }

        $locale = $order->receiverUser?->locale->value ?? Locale::Ar->value;

        $whatsAppSender->sendTemplate(
            PhoneNumber::from($order->receiver_phone),
            config()->string('tayari.whatsapp.tracking_template'),
            config()->string("tayari.whatsapp.template_languages.{$locale}"),
            [$order->code, $order->sender->businessProfile?->business_name ?? $order->sender->name],
            $order->tracking_token,
        );

        $order->forceFill(['whatsapp_sent_at' => now()])->save();
    }
}
