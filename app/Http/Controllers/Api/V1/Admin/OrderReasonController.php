<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domains\Orders\Actions\ActivateOrderReasonAction;
use App\Domains\Orders\Actions\CreateOrderReasonAction;
use App\Domains\Orders\Actions\DeactivateOrderReasonAction;
use App\Domains\Orders\Actions\DeleteOrderReasonAction;
use App\Domains\Orders\Actions\UpdateOrderReasonAction;
use App\Domains\Orders\Models\OrderReason;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\ListOrderReasonsRequest;
use App\Http\Requests\Api\V1\Admin\StoreOrderReasonRequest;
use App\Http\Requests\Api\V1\Admin\UpdateOrderReasonRequest;
use App\Http\Resources\Api\V1\Admin\OrderReasonResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as HttpStatus;

class OrderReasonController extends Controller
{
    /**
     * @var list<string>
     */
    private const array COUNTS = ['cancelledOrders', 'notDeliveredOrders'];

    /**
     * Active and inactive cancel and not-delivered reasons, by type, in sort order.
     */
    public function index(ListOrderReasonsRequest $request): AnonymousResourceCollection
    {
        $reasons = OrderReason::query()
            ->withCount(self::COUNTS)
            ->when($request->type(), fn ($query, $type) => $query->ofType($type))
            ->when($request->isActive() !== null, fn ($query) => $query->where('is_active', $request->isActive()))
            ->when($request->search() !== null, fn ($query) => $query->whereNameLike($request->search()))
            ->orderBy('type')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->paginate($request->perPage());

        return OrderReasonResource::collection($reasons);
    }

    /**
     * Show one order reason with its names in every language.
     */
    public function show(OrderReason $orderReason): OrderReasonResource
    {
        return OrderReasonResource::make($orderReason->loadCount(self::COUNTS));
    }

    /**
     * Create a cancel or not-delivered reason.
     */
    public function store(StoreOrderReasonRequest $request, CreateOrderReasonAction $createReason): JsonResponse
    {
        $reason = $createReason->handle(
            $request->type(),
            $request->validated('name'),
            $request->boolean('is_active', true),
            $request->has('sort_order') ? (int) $request->validated('sort_order') : null,
        );

        return OrderReasonResource::make($reason->loadCount(self::COUNTS))
            ->response()
            ->setStatusCode(HttpStatus::HTTP_CREATED);
    }

    /**
     * Update an order reason; send only the fields that change. The type never changes.
     */
    public function update(UpdateOrderReasonRequest $request, OrderReason $orderReason, UpdateOrderReasonAction $updateReason): OrderReasonResource
    {
        return OrderReasonResource::make($updateReason->handle($orderReason, $request->validated())->loadCount(self::COUNTS));
    }

    /**
     * Let people pick the reason again.
     */
    public function activate(OrderReason $orderReason, ActivateOrderReasonAction $activateReason): OrderReasonResource
    {
        return OrderReasonResource::make($activateReason->handle($orderReason)->loadCount(self::COUNTS));
    }

    /**
     * Stop people picking the reason; past orders keep it.
     */
    public function deactivate(OrderReason $orderReason, DeactivateOrderReasonAction $deactivateReason): OrderReasonResource
    {
        return OrderReasonResource::make($deactivateReason->handle($orderReason)->loadCount(self::COUNTS));
    }

    /**
     * Delete a reason no order uses.
     */
    public function destroy(OrderReason $orderReason, DeleteOrderReasonAction $deleteReason): Response
    {
        $deleteReason->handle($orderReason);

        return response()->noContent();
    }
}
