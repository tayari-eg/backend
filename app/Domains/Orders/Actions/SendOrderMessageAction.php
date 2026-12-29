<?php

namespace App\Domains\Orders\Actions;

use App\Domains\Orders\Enums\OrderMessageSide;
use App\Domains\Orders\Events\OrderMessageSent;
use App\Domains\Orders\Models\Order;
use App\Domains\Orders\Models\OrderMessage;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PDOException;
use RuntimeException;

class SendOrderMessageAction
{
    /**
     * Saves a message from one side of the order to the other; OrderMessageSent then pushes it. The same key from the
     * same sender returns the message it already saved (wasRecentlyCreated is false), even after the chat closed. The
     * order row is locked before the insert, so a message can't cross the end of the order, and the ids of one chat are
     * committed in order: polling by id never skips one.
     * Never call this inside another transaction: the order lock and the re-read after a duplicate key both need this
     * transaction to end here.
     *
     * @throws AuthorizationException when the sender is not that side of the order
     * @throws ValidationException when the chat is closed (errors.status), or the key belongs to another order's message (errors.idempotency_key)
     */
    public function handle(Order $order, User $sender, OrderMessageSide $side, #[\SensitiveParameter] string $body, string $idempotencyKey): OrderMessage
    {
        try {
            return DB::transaction(function () use ($order, $sender, $side, $body, $idempotencyKey): OrderMessage {
                $order = Order::query()->lockForUpdate()->findOrFail($order->id);
                $existing = $this->existingMessage($order, $sender, $idempotencyKey);

                if ($existing !== null) {
                    return $existing;
                }

                $this->ensureCanSend($order, $sender, $side);

                $message = new OrderMessage;
                $message->forceFill([
                    'order_id' => $order->id,
                    'sender_id' => $sender->id,
                    'sender_side' => $side,
                    'body' => $body,
                    'idempotency_key' => $idempotencyKey,
                ])->save();

                OrderMessageSent::dispatch($message);

                return $message;
            });
        } catch (UniqueConstraintViolationException $exception) {
            // Two orders lock different rows, so the same key can race on both. Read outside the failed transaction.
            return $this->existingMessage($order, $sender, $idempotencyKey) ?? throw $this->withoutMessageText($exception);
        } catch (PDOException $exception) {
            throw $this->withoutMessageText($exception);
        }
    }

    /**
     * @throws ValidationException (errors.idempotency_key) when the key belongs to another order's message
     */
    private function existingMessage(Order $order, User $sender, string $idempotencyKey): ?OrderMessage
    {
        $message = OrderMessage::query()->where('sender_id', $sender->id)->where('idempotency_key', $idempotencyKey)->first();

        if ($message !== null && $message->order_id !== $order->id) {
            throw ValidationException::withMessages(['idempotency_key' => __('orders.message_key_used')]);
        }

        return $message;
    }

    private function ensureCanSend(Order $order, User $sender, OrderMessageSide $side): void
    {
        $partyId = $side === OrderMessageSide::Business ? $order->sender_id : $order->tayar_id;

        if ($partyId !== $sender->id) {
            throw new AuthorizationException;
        }

        if (! $order->isChatOpen()) {
            throw ValidationException::withMessages(['status' => __($order->status->isActive() ? 'orders.chat_not_open' : 'orders.chat_closed')]);
        }
    }

    /**
     * Database errors can carry the SQL with its values, so the message text would reach the logs and Sentry. Keeps only
     * the codes.
     */
    private function withoutMessageText(PDOException $exception): RuntimeException
    {
        // Laravel's DeadlockException has no codes of its own, only the exception it wraps.
        while ($exception->errorInfo === null && $exception->getPrevious() instanceof PDOException) {
            $exception = $exception->getPrevious();
        }

        $sqlState = $exception->errorInfo[0] ?? $exception->getCode();
        $driverCode = $exception->errorInfo[1] ?? 'none';

        return new RuntimeException("The order message could not be saved (SQLSTATE {$sqlState}, driver code {$driverCode}).");
    }
}
