<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domains\Accounts\Actions\CreateBusinessProfileAction;
use App\Domains\Accounts\Actions\DeleteBusinessProfileAction;
use App\Domains\Accounts\Actions\UpdateBusinessProfileAction;
use App\Domains\Accounts\Models\BusinessProfile;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\StoreBusinessProfileRequest;
use App\Http\Requests\Api\V1\Admin\UpdateBusinessProfileRequest;
use App\Http\Resources\Api\V1\Client\BusinessProfileResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as HttpStatus;

class BusinessProfileController extends Controller
{
    /**
     * @var list<string>
     */
    public const array RELATIONS = ['user', 'businessType', 'links', 'media', 'reviewer'];

    /**
     * Create the business profile of a business account (multipart), with its documents. It still waits for approval.
     */
    public function store(StoreBusinessProfileRequest $request, User $customer, CreateBusinessProfileAction $createBusinessProfile): JsonResponse
    {
        $profile = $createBusinessProfile->handle($customer, $request->profileAttributes(), $request->documents(), $request->links());

        return BusinessProfileResource::make($profile->load(self::RELATIONS))
            ->response()
            ->setStatusCode(HttpStatus::HTTP_CREATED);
    }

    /**
     * Update a business profile; send only the fields that change. An approved profile stays approved.
     */
    public function update(UpdateBusinessProfileRequest $request, BusinessProfile $businessProfile, UpdateBusinessProfileAction $updateBusinessProfile): BusinessProfileResource
    {
        $profile = $updateBusinessProfile->handle($businessProfile, $request->profileAttributes(), $request->links(), byStaff: true);

        return BusinessProfileResource::make($profile->load(self::RELATIONS));
    }

    /**
     * Delete the profile of a business with no orders and no wallet transactions; the account stays.
     */
    public function destroy(BusinessProfile $businessProfile, DeleteBusinessProfileAction $deleteBusinessProfile): Response
    {
        $deleteBusinessProfile->handle($businessProfile);

        return response()->noContent();
    }
}
