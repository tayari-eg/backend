<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domains\Accounts\Actions\SubmitNationalIdAction;
use App\Domains\Accounts\Enums\DocumentCollection;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\StoreNationalIdRequest;
use App\Http\Resources\Api\V1\Admin\CustomerResource;
use App\Models\User;

class UserNationalIdController extends Controller
{
    /**
     * Upload a customer's national ID (front and back). A new upload clears the previous review.
     */
    public function __invoke(StoreNationalIdRequest $request, User $customer, SubmitNationalIdAction $submitNationalId): CustomerResource
    {
        $submitNationalId->handle(
            $customer,
            $request->file(DocumentCollection::NationalIdFront->value),
            $request->file(DocumentCollection::NationalIdBack->value),
        );

        return CustomerResource::make($customer->load(UserController::DETAIL_RELATIONS));
    }
}
