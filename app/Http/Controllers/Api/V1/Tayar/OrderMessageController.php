<?php

namespace App\Http\Controllers\Api\V1\Tayar;

use App\Domains\Orders\Actions\ListOrderMessagesAction;
use App\Domains\Orders\Actions\MarkOrderMessagesReadAction;
use App\Domains\Orders\Actions\SendOrderMessageAction;
use App\Domains\Orders\Enums\OrderMessageSide;
use App\Domains\Orders\Models\Order;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Tayar\ListOrderMessagesRequest;
use App\Http\Requests\Api\V1\Tayar\ReadOrderMessagesRequest;
use App\Http\Requests\Api\V1\Tayar\StoreOrderMessageRequest;
use App\Http\Resources\Api\V1\OrderMessageResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

class OrderMessageController extends Controller
{
    /**
     * The chat with the business, newest first with cursor pages; with after_id, only newer messages, oldest first.
     * Never marks anything as read.
     */
    public function index(ListOrderMessagesRequest $request, Order $order, ListOrderMessagesAction $listMessages): AnonymousResourceCollection
    {
        $page = $listMessages->handle($order, $request->afterId(), $request->requestedPerPage(), OrderMessageSide::Tayar);

        return OrderMessageResource::collection($page->messages)->additional(['meta' => $page->meta]);
    }

    /**
     * Write to the business while the order is accepted, picked up or on the way. Sending the same idempotency_key again
     * returns the message already sent (200) instead of a second one (201).
     */
    public function store(StoreOrderMessageRequest $request, Order $order, SendOrderMessageAction $sendMessage): JsonResponse
    {
        $message = $sendMessage->handle($order, $request->user(), OrderMessageSide::Tayar, $request->body(), $request->idempotencyKey());

        return OrderMessageResource::make($message)
            ->response()
            ->setStatusCode($message->wasRecentlyCreated ? Response::HTTP_CREATED : Response::HTTP_OK);
    }

    /**
     * Mark the messages from the business up to last_message_id as read, and return the new unread count.
     */
    public function markRead(ReadOrderMessagesRequest $request, Order $order, MarkOrderMessagesReadAction $markRead): JsonResponse
    {
        return response()->json(['data' => ['unread_count' => $markRead->handle($order, OrderMessageSide::Tayar, $request->lastMessageId())]]);
    }
}
