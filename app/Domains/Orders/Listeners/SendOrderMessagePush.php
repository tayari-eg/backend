<?php

namespace App\Domains\Orders\Listeners;

use App\Domains\Accounts\Actions\SendPushNotificationAction;
use App\Domains\Orders\Enums\OrderMessageSide;
use App\Domains\Orders\Enums\OrderPushType;
use App\Domains\Orders\Events\OrderMessageSent;
use App\Domains\Orders\Models\OrderMessage;
use App\Jobs\SendPushToDevice;
use Closure;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendOrderMessagePush
{
    private const int PREVIEW_LENGTH = 100;

    public function __construct(private SendPushNotificationAction $sendPush) {}

    /**
     * Tells the other side. Sends after the response, not through the queue: the shared host drains the queue once a
     * minute, and the text would sit in the jobs table. That means no retries; an open chat also polls. Not kept in the
     * inbox: the chat itself is the record. Only the devices seen last get it, because the sends hold a PHP worker.
     */
    public function handle(OrderMessageSent $event): void
    {
        $message = $event->message;

        $this->withoutFailing($message, function () use ($message): void {
            $message->loadMissing(['sender.businessProfile', 'order.sender', 'order.tayar']);
            $recipientSide = $message->sender_side->other();
            $type = OrderPushType::OrderMessage;

            $jobs = $this->sendPush->handle(
                $recipientSide === OrderMessageSide::Business ? $message->order->sender : $message->order->tayar,
                $type->value,
                $type->titleKey(),
                $type->bodyKey(),
                ['sender' => $message->senderDisplayName(), 'code' => $message->order->code, 'message' => grapheme_substr($message->body, 0, self::PREVIEW_LENGTH)],
                ['order_id' => $message->order_id, 'message_id' => $message->id, 'recipient_side' => $recipientSide->appMode()->value],
                queue: false,
                store: false,
            );

            $jobs = $jobs
                ->sortByDesc(fn (SendPushToDevice $job) => [$job->device->last_seen_at, $job->device->id])
                ->take(config()->integer('tayari.chat.push_max_devices'));

            if ($jobs->isNotEmpty()) {
                app()->terminating(fn () => $this->sendInTurn($message, $jobs));
            }
        });
    }

    /**
     * One device after the other. No new send starts once the time is up, or after FCM could not be reached: the next
     * device would wait for the same timeout. Any other error is only that device's.
     *
     * @param  Collection<int, SendPushToDevice>  $jobs
     */
    private function sendInTurn(OrderMessage $message, Collection $jobs): void
    {
        $stopAt = now()->addSeconds(config()->integer('tayari.chat.push_max_seconds'));

        foreach ($jobs as $job) {
            if (now()->greaterThanOrEqualTo($stopAt)) {
                Log::warning('Order message push stopped: out of time', ['order_id' => $message->order_id, 'message_id' => $message->id]);

                return;
            }

            $exception = $this->withoutFailing($message, fn () => Bus::dispatchSync($job));

            if ($exception !== null && $this->isConnectionFailure($exception)) {
                return;
            }
        }
    }

    /**
     * The access token request throws Guzzle's own exceptions, the FCM request Laravel's.
     */
    private function isConnectionFailure(Throwable $exception): bool
    {
        return $exception instanceof ConnectionException
            || ($exception instanceof TransferException && ! $exception instanceof BadResponseException);
    }

    /**
     * Logs only the exception class: a reported exception can carry the message text in its stack trace arguments.
     */
    private function withoutFailing(OrderMessage $message, Closure $callback): ?Throwable
    {
        try {
            $callback();

            return null;
        } catch (Throwable $exception) {
            Log::warning('Order message push not sent', [
                'order_id' => $message->order_id,
                'message_id' => $message->id,
                'exception' => $exception::class,
            ]);

            return $exception;
        }
    }
}
