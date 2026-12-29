<?php

namespace App\Domains\Orders\Data;

use App\Domains\Orders\Models\OrderMessage;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Support\Collection;

/**
 * Some messages of one order's chat, with the meta that goes beside them in the response.
 */
final readonly class OrderMessagesPage
{
    /**
     * @param  CursorPaginator<int, OrderMessage>|Collection<int, OrderMessage>  $messages
     * @param  array{has_more?: bool, can_send?: bool, unread_count?: int, last_read_message_id?: ?int}  $meta
     */
    public function __construct(public CursorPaginator|Collection $messages, public array $meta) {}
}
