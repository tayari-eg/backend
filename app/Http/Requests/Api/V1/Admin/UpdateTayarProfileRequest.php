<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Domains\Tayars\Models\TayarProfile;
use App\Http\Requests\Api\V1\Client\UpdateTayarProfileRequest as ClientUpdateTayarProfileRequest;

class UpdateTayarProfileRequest extends ClientUpdateTayarProfileRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function tayarProfile(): ?TayarProfile
    {
        $profile = $this->route('tayarProfile');

        return $profile instanceof TayarProfile ? $profile : null;
    }
}
