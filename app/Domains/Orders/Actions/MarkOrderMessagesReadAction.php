<?php

namespace App\Domains\Orders\Actions;

use App\Domains\Orders\Enums\OrderMessageSide;
use App\Domains\Orders\Models\Order;
use Illuminate\Support\Facades\DB;

class MarkOrderMessagesReadAction
{
    /**
     * Marks the other side's messages up to that id as read, also after the chat closed; messages already read keep
     * their time. Returns how many are still unread. The order row is locked first, as when sending, so the two can't
     * deadlock.
     */
    public function handle(Order $order, OrderMessageSide $reader, int $lastMessageId): int
    {
        return DB::transaction(function () use ($order, $reader, $lastMessageId): int {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);

            $order->messages()->unreadBy($reader)->where('id', '<=', $lastMessageId)->update(['read_at' => now()]);

            return $order->messages()->unreadBy($reader)->count();
        });
    }
}
