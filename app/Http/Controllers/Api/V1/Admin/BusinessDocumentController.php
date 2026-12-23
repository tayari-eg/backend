<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domains\Accounts\Actions\ReplaceBusinessDocumentAction;
use App\Domains\Accounts\Enums\DocumentCollection;
use App\Domains\Accounts\Models\BusinessProfile;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\StoreBusinessDocumentRequest;
use App\Http\Resources\Api\V1\Client\BusinessProfileResource;

class BusinessDocumentController extends Controller
{
    /**
     * Upload or replace one document of a business. An approved profile stays approved.
     */
    public function __invoke(StoreBusinessDocumentRequest $request, BusinessProfile $businessProfile, DocumentCollection $collection, ReplaceBusinessDocumentAction $replaceBusinessDocument): BusinessProfileResource
    {
        $profile = $replaceBusinessDocument->handle($businessProfile, $collection, $request->file('file'), byStaff: true);

        return BusinessProfileResource::make($profile->load(BusinessProfileController::RELATIONS));
    }
}
