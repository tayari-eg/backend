<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domains\Pricing\Actions\CalculateShippingFeeAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\EstimateOrderRequest;
use App\Http\Resources\Api\V1\Client\OrderEstimateResource;

class OrderEstimateController extends Controller
{
    /**
     * Price a trip before creating or changing an order for a business; nothing is saved.
     */
    public function __invoke(EstimateOrderRequest $request, CalculateShippingFeeAction $calculateShippingFee): OrderEstimateResource
    {
        return OrderEstimateResource::make($calculateShippingFee->handle($request->pickup(), $request->dropoff(), $request->category()));
    }
}
