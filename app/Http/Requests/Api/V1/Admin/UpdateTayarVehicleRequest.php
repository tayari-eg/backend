<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Domains\Tayars\Models\TayarProfile;
use App\Http\Requests\Api\V1\Client\UpdateTayarVehicleRequest as ClientUpdateTayarVehicleRequest;
use Symfony\Component\HttpFoundation\Response;

class UpdateTayarVehicleRequest extends ClientUpdateTayarVehicleRequest
{
    public function authorize(): bool
    {
        abort_if($this->tayarProfile()?->vehicle === null, Response::HTTP_NOT_FOUND);

        return true;
    }

    protected function tayarProfile(): ?TayarProfile
    {
        $profile = $this->route('tayarProfile');

        return $profile instanceof TayarProfile ? $profile : null;
    }
}
