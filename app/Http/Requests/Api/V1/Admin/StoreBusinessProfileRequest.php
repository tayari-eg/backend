<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Http\Requests\Api\V1\Client\StoreBusinessProfileRequest as ClientStoreBusinessProfileRequest;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Validation\Validator;

class StoreBusinessProfileRequest extends ClientStoreBusinessProfileRequest
{
    public function authorize(): Response
    {
        return Response::allow();
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            /** @var User $customer */
            $customer = $this->route('customer');

            if (! $customer->isBusiness()) {
                $validator->errors()->add('customer', __('admin.customer_not_business'));
            } elseif ($customer->businessProfile()->exists()) {
                $validator->errors()->add('customer', __('admin.customer_has_business_profile'));
            }
        }];
    }
}
