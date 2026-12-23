<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Domains\Orders\Actions\UpdateOrderAction;
use App\Http\Requests\Api\V1\Client\Orders\StoreOrderRequest as ClientStoreOrderRequest;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Arr;

class UpdateOrderRequest extends ClientStoreOrderRequest
{
    public function authorize(): Response
    {
        return Response::allow();
    }

    /**
     * Send only the fields that change. A point needs both coordinates, and a new route or category needs the new
     * shipping_fee from Estimate order price.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = Arr::except(parent::rules(), 'idempotency_key');

        foreach ($rules as $field => $fieldRules) {
            $presence = match ($field) {
                'pickup_lat' => 'required_with:pickup_lng',
                'pickup_lng' => 'required_with:pickup_lat',
                'dropoff_lat' => 'required_with:dropoff_lng',
                'dropoff_lng' => 'required_with:dropoff_lat',
                'shipping_fee' => 'required_with:'.implode(',', UpdateOrderAction::PRICED_ATTRIBUTES),
                default => null,
            };

            $rules[$field] = $presence === null
                ? ['sometimes', ...$fieldRules]
                : [$presence, ...array_values(array_diff($fieldRules, ['required']))];
        }

        return $rules;
    }

    /**
     * The fields sent, with amounts and coordinates as decimal strings, so no float reaches the Action.
     *
     * @return array<string, mixed>
     */
    public function changedAttributes(): array
    {
        return collect($this->validated())
            ->map(fn (mixed $value, string $field): mixed => match (true) {
                $value === null => null,
                $field === 'category_id' => (int) $value,
                default => (string) $value,
            })
            ->all();
    }
}
