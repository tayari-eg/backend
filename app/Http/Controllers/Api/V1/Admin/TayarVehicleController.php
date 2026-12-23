<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domains\Tayars\Actions\AddTayarVehicleAction;
use App\Domains\Tayars\Actions\DeleteTayarVehicleAction;
use App\Domains\Tayars\Actions\UpdateTayarVehicleAction;
use App\Domains\Tayars\Models\TayarProfile;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\StoreTayarVehicleRequest;
use App\Http\Requests\Api\V1\Admin\UpdateTayarVehicleRequest;
use App\Http\Resources\Api\V1\TayarProfileResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as HttpStatus;

class TayarVehicleController extends Controller
{
    /**
     * Add a vehicle (multipart) to a tayar who has none. The application then waits for approval.
     */
    public function store(StoreTayarVehicleRequest $request, TayarProfile $tayarProfile, AddTayarVehicleAction $addTayarVehicle): JsonResponse
    {
        $addTayarVehicle->handle($tayarProfile, $request->vehicleAttributes(), $request->vehicleDocuments());

        return $this->profile($tayarProfile)
            ->response()
            ->setStatusCode(HttpStatus::HTTP_CREATED);
    }

    /**
     * Update a tayar's vehicle; send only the fields that change. An approved tayar stays approved.
     */
    public function update(UpdateTayarVehicleRequest $request, TayarProfile $tayarProfile, UpdateTayarVehicleAction $updateTayarVehicle): TayarProfileResource
    {
        $updateTayarVehicle->handle($tayarProfile->vehicle, $request->vehicleAttributes(), byStaff: true);

        return $this->profile($tayarProfile);
    }

    /**
     * Delete a vehicle no order was offered to or delivered with. The application goes back to pending.
     */
    public function destroy(TayarProfile $tayarProfile, DeleteTayarVehicleAction $deleteTayarVehicle): Response
    {
        $deleteTayarVehicle->handle($tayarProfile->vehicle ?? abort(HttpStatus::HTTP_NOT_FOUND));

        return response()->noContent();
    }

    private function profile(TayarProfile $tayarProfile): TayarProfileResource
    {
        return TayarProfileResource::make($tayarProfile->refresh()->load(TayarApplicationReviewController::DETAIL_RELATIONS));
    }
}
