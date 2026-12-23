<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Http\Requests\Api\V1\Client\Orders\EstimateOrderRequest as ClientEstimateOrderRequest;
use Illuminate\Auth\Access\Response;

class EstimateOrderRequest extends ClientEstimateOrderRequest
{
    public function authorize(): Response
    {
        return Response::allow();
    }
}
