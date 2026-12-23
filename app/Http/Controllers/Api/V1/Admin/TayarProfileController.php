<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domains\Tayars\Actions\DeleteTayarProfileAction;
use App\Domains\Tayars\Actions\SubmitTayarApplicationAction;
use App\Domains\Tayars\Actions\UpdateTayarApplicationAction;
use App\Domains\Tayars\Models\TayarProfile;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\StoreTayarProfileRequest;
use App\Http\Requests\Api\V1\Admin\UpdateTayarProfileRequest;
use App\Http\Resources\Api\V1\TayarProfileResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as HttpStatus;

class TayarProfileController extends Controller
{
    /**
     * Create the tayar application of an account (multipart), with its documents and vehicle. It still waits for approval.
     */
    public function store(StoreTayarProfileRequest $request, User $customer, SubmitTayarApplicationAction $submitTayarApplication): JsonResponse
    {
        $profile = $submitTayarApplication->handle(
            $customer,
            $request->validated('national_id_number'),
            $request->vehicleAttributes(),
            $request->documents(),
            $request->vehicleDocuments(),
        );

        return TayarProfileResource::make($profile->load(TayarApplicationReviewController::DETAIL_RELATIONS))
            ->response()
            ->setStatusCode(HttpStatus::HTTP_CREATED);
    }

    /**
     * Change a tayar's national ID number. An approved tayar stays approved.
     */
    public function update(UpdateTayarProfileRequest $request, TayarProfile $tayarProfile, UpdateTayarApplicationAction $updateTayarApplication): TayarProfileResource
    {
        $profile = $updateTayarApplication->handle($tayarProfile, $request->validated(), byStaff: true);

        return TayarProfileResource::make($profile->load(TayarApplicationReviewController::DETAIL_RELATIONS));
    }

    /**
     * Delete the application of a tayar with no orders, offers or wallet transactions; the account stays.
     */
    public function destroy(TayarProfile $tayarProfile, DeleteTayarProfileAction $deleteTayarProfile): Response
    {
        $deleteTayarProfile->handle($tayarProfile);

        return response()->noContent();
    }
}
