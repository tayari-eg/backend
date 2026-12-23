<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domains\Tayars\Actions\ReplaceVehicleDocumentAction;
use App\Domains\Tayars\Enums\VehicleDocument;
use App\Domains\Tayars\Models\TayarProfile;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\StoreVehicleDocumentRequest;
use App\Http\Resources\Api\V1\TayarProfileResource;
use Symfony\Component\HttpFoundation\Response as HttpStatus;

class VehicleDocumentController extends Controller
{
    /**
     * Replace the vehicle licence, or all the vehicle photos, of a tayar. An approved tayar stays approved.
     */
    public function __invoke(StoreVehicleDocumentRequest $request, TayarProfile $tayarProfile, VehicleDocument $collection, ReplaceVehicleDocumentAction $replaceVehicleDocument): TayarProfileResource
    {
        $replaceVehicleDocument->handle($tayarProfile->vehicle ?? abort(HttpStatus::HTTP_NOT_FOUND), $collection, $request->uploadedFiles(), byStaff: true);

        return TayarProfileResource::make($tayarProfile->refresh()->load(TayarApplicationReviewController::DETAIL_RELATIONS));
    }
}
