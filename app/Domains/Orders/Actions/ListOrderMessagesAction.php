<?php

namespace App\Domains\Orders\Actions;

use App\Domains\Orders\Data\OrderMessagesPage;
use App\Domains\Orders\Enums\OrderMessageSide;
use App\Domains\Orders\Models\Order;
use App\Domains\Orders\Models\OrderMessage;

class ListOrderMessagesAction
{
    /**
     * An order's chat: newest first with cursor pages, or, with $afterId, the messages after that id, oldest first, with
     * has_more. The meta holds the chat state of $reader; staff read with no reader, and get the senders instead. Never
     * marks anything as read.
     */
    public function handle(Order $order, ?int $afterId, ?int $perPage, ?OrderMessageSide $reader = null): OrderMessagesPage
    {
        $query = $order->messages()->when($reader === null, fn ($messages) => $messages->with('sender.businessProfile'));

        if ($afterId === null) {
            $messages = $query->orderByDesc('id')->cursorPaginate($perPage ?? config()->integer('tayari.pagination.per_page'));

            return new OrderMessagesPage($messages, $this->chatState($order, $reader));
        }

        $limit = $perPage ?? config()->integer('tayari.pagination.max_per_page');
        $messages = $query->where('id', '>', $afterId)->orderBy('id')->limit($limit + 1)->get();

        return new OrderMessagesPage(
            $messages->take($limit),
            ['has_more' => $messages->count() > $limit, ...$this->chatState($order, $reader)],
        );
    }

    /**
     * @return array{can_send?: bool, unread_count?: int, last_read_message_id?: ?int}
     */
    private function chatState(Order $order, ?OrderMessageSide $reader): array
    {
        if ($reader === null) {
            return [];
        }

        $lastReadId = OrderMessage::query()
            ->where('order_id', $order->id)
            ->where('sender_side', $reader)
            ->whereNotNull('read_at')
            ->max('id');

        return [
            'can_send' => $order->isChatOpen(),
            'unread_count' => $order->messages()->unreadBy($reader)->count(),
            'last_read_message_id' => $lastReadId === null ? null : (int) $lastReadId,
        ];
    }
}
