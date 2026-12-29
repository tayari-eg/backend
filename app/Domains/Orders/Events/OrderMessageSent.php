<?php

namespace App\Domains\Orders\Events;

use App\Domains\Orders\Models\OrderMessage;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A new chat message. Not fired when an idempotency key returns an existing message.
 */
class OrderMessageSent implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(public OrderMessage $message) {}
}
