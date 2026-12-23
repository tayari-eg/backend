<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Http\Requests\Api\V1\Client\UpdateBusinessProfileRequest as ClientUpdateBusinessProfileRequest;

class UpdateBusinessProfileRequest extends ClientUpdateBusinessProfileRequest
{
    public function authorize(): bool
    {
        return true;
    }
}
