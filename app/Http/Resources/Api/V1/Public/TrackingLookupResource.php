<?php

namespace App\Http\Resources\Api\V1\Public;

use App\Domains\Orders\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Only the token: the website opens the tracking page with it.
 *
 * @mixin Order
 */
class TrackingLookupResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'tracking_token' => $this->tracking_token,
        ];
    }
}
