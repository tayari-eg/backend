<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domains\Incentives\Actions\CreateTayarRankAction;
use App\Domains\Incentives\Actions\DeleteTayarRankAction;
use App\Domains\Incentives\Actions\UpdateTayarRankAction;
use App\Domains\Incentives\Models\TayarRank;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\StoreTayarRankRequest;
use App\Http\Requests\Api\V1\Admin\UpdateTayarRankRequest;
use App\Http\Resources\Api\V1\Admin\TayarRankResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as HttpStatus;

class TayarRankController extends Controller
{
    /**
     * Every tayar rank, lowest level first, with how many tayars hold it.
     */
    public function index(): AnonymousResourceCollection
    {
        return TayarRankResource::collection(TayarRank::query()->withCount('tayarProfiles')->orderBy('level')->get());
    }

    /**
     * Show one rank with its names in every language.
     */
    public function show(TayarRank $tayarRank): TayarRankResource
    {
        return TayarRankResource::make($tayarRank->loadCount('tayarProfiles'));
    }

    /**
     * Create a rank above the current top one. Tayars move at the next nightly run.
     */
    public function store(StoreTayarRankRequest $request, CreateTayarRankAction $createTayarRank): JsonResponse
    {
        return TayarRankResource::make($createTayarRank->handle($request->validated())->loadCount('tayarProfiles'))
            ->response()
            ->setStatusCode(HttpStatus::HTTP_CREATED);
    }

    /**
     * Delete a rank no tayar holds or ever held; the starting rank always stays.
     */
    public function destroy(TayarRank $tayarRank, DeleteTayarRankAction $deleteTayarRank): Response
    {
        $deleteTayarRank->handle($tayarRank);

        return response()->noContent();
    }

    /**
     * Update a rank's name, thresholds or colour; send only the fields that change. Tayars move at the next nightly run.
     */
    public function update(UpdateTayarRankRequest $request, TayarRank $tayarRank, UpdateTayarRankAction $updateTayarRank): TayarRankResource
    {
        return TayarRankResource::make($updateTayarRank->handle($tayarRank, $request->validated())->loadCount('tayarProfiles'));
    }
}
