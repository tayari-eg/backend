<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domains\Tayars\Actions\ReplaceTayarDocumentAction;
use App\Domains\Tayars\Enums\TayarDocument;
use App\Domains\Tayars\Models\TayarProfile;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\StoreTayarDocumentRequest;
use App\Http\Resources\Api\V1\TayarProfileResource;

class TayarDocumentController extends Controller
{
    /**
     * Upload or replace one document of a tayar. An approved tayar stays approved.
     */
    public function __invoke(StoreTayarDocumentRequest $request, TayarProfile $tayarProfile, TayarDocument $collection, ReplaceTayarDocumentAction $replaceTayarDocument): TayarProfileResource
    {
        $profile = $replaceTayarDocument->handle($tayarProfile, $collection, $request->file('file'), byStaff: true);

        return TayarProfileResource::make($profile->load(TayarApplicationReviewController::DETAIL_RELATIONS));
    }
}
