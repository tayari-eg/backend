<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domains\Orders\Actions\CancelOrderAction;
use App\Domains\Orders\Actions\CloseUndeliveredOrderAction;
use App\Domains\Orders\Actions\CreateOrderAction;
use App\Domains\Orders\Actions\DeleteOrderAction;
use App\Domains\Orders\Actions\ResendReceiverCodesAction;
use App\Domains\Orders\Actions\UpdateOrderAction;
use App\Domains\Orders\Models\Order;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\CancelOrderRequest;
use App\Http\Requests\Api\V1\Admin\ListOrdersRequest;
use App\Http\Requests\Api\V1\Admin\MarkNotDeliveredRequest;
use App\Http\Requests\Api\V1\Admin\StoreOrderRequest;
use App\Http\Requests\Api\V1\Admin\UpdateOrderRequest;
use App\Http\Resources\Api\V1\Admin\OrderResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as HttpStatus;

class OrderController extends Controller
{
    /**
     * @var list<string>
     */
    private const array LIST_RELATIONS = ['sender.businessProfile', 'category', 'mode', 'tayar', 'workSession.vehicle.vehicleType', 'cancelFeeOwedTo'];

    /**
     * @var list<string>
     */
    private const array DETAIL_RELATIONS = ['sender.businessProfile', 'category', 'mode', 'tayar', 'workSession.vehicle.vehicleType', 'cancelFeeOwedTo', 'canceller', 'cancelReason', 'notDeliveredReason', 'media', 'statusHistories.changer', 'ratings'];

    /**
     * Every order, newest first, with filters and a search by order code or phone.
     */
    public function index(ListOrdersRequest $request): AnonymousResourceCollection
    {
        $phone = $request->searchPhone();
        $code = $request->searchCode();
        // Looked up first so both sides of the OR use an index (receiver_phone, and sender_id).
        $senderIds = $phone !== null ? User::query()->where('phone', $phone->value)->pluck('id') : collect();

        $orders = Order::query()
            ->with(self::LIST_RELATIONS)
            ->when($request->status(), fn ($query, $status) => $query->where('status', $status))
            ->when($request->integerFilter('sender_id'), fn ($query, int $senderId) => $query->where('sender_id', $senderId))
            ->when($request->integerFilter('tayar_id'), fn ($query, int $tayarId) => $query->where('tayar_id', $tayarId))
            ->when($request->integerFilter('category_id'), fn ($query, int $categoryId) => $query->where('category_id', $categoryId))
            ->when($request->integerFilter('mode_id'), fn ($query, int $modeId) => $query->where('mode_id', $modeId))
            ->when($request->createdFrom(), fn ($query, $from) => $query->where('created_at', '>=', $from))
            ->when($request->createdTo(), fn ($query, $to) => $query->where('created_at', '<=', $to))
            ->when($phone !== null, fn ($query) => $query->where(fn ($matches) => $matches
                ->where('receiver_phone', $phone->value)
                ->orWhereIn('sender_id', $senderIds)))
            ->when($code !== null, fn ($query) => $query->where('code', $code))
            ->orderByDesc('id')
            ->paginate($request->perPage());

        return OrderResource::collection($orders);
    }

    /**
     * One order with its fee breakdown and full status history.
     */
    public function show(Order $order): OrderResource
    {
        return OrderResource::make($order->load(self::DETAIL_RELATIONS));
    }

    /**
     * Create an order for an approved business at the shipping fee from Estimate order price; the search for a tayar
     * starts at once. Sending the same idempotency_key again returns the order already created (200).
     */
    public function store(StoreOrderRequest $request, CreateOrderAction $createOrder): JsonResponse
    {
        $order = $createOrder->handle($request->sender(), $request->orderAttributes(), $request->user());

        return OrderResource::make($order->load(self::DETAIL_RELATIONS))
            ->response()
            ->setStatusCode($order->wasRecentlyCreated ? HttpStatus::HTTP_CREATED : HttpStatus::HTTP_OK);
    }

    /**
     * Change an order no tayar accepted yet; send only the fields that change. Its open offers are withdrawn and the
     * search starts again.
     */
    public function update(UpdateOrderRequest $request, Order $order, UpdateOrderAction $updateOrder): OrderResource
    {
        $order = $updateOrder->handle($order, $request->changedAttributes(), $request->user());

        return OrderResource::make($order->load(self::DETAIL_RELATIONS));
    }

    /**
     * Delete an order no tayar ever accepted.
     */
    public function destroy(Request $request, Order $order, DeleteOrderAction $deleteOrder): Response
    {
        $deleteOrder->handle($order, $request->user());

        return response()->noContent();
    }

    /**
     * Close a picked-up or ongoing order as not delivered, without a code, when the receiver can't be reached.
     */
    public function notDelivered(MarkNotDeliveredRequest $request, Order $order, CloseUndeliveredOrderAction $closeUndeliveredOrder): OrderResource
    {
        $order = $closeUndeliveredOrder->handle($order, $request->user(), $request->notDeliveredReason(), $request->requiredNote());

        return OrderResource::make($order->load(self::DETAIL_RELATIONS));
    }

    /**
     * Send the receiver new delivery and refusal codes by SMS (after a lock-out or a lost SMS).
     */
    public function resendCodes(Order $order, ResendReceiverCodesAction $resendReceiverCodes): Response
    {
        $resendReceiverCodes->handle($order);

        return response()->noContent();
    }

    /**
     * Cancel an order before pickup, with a cancel reason and an optional note, never with a fee; an accepted order keeps its tayar.
     */
    public function cancel(CancelOrderRequest $request, Order $order, CancelOrderAction $cancelOrder): OrderResource
    {
        $order = $cancelOrder->handle($order, $request->user(), $request->cancelReason(), $request->note());

        return OrderResource::make($order->load(self::DETAIL_RELATIONS));
    }
}
