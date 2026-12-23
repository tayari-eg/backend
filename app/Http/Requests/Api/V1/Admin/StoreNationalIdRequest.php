<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Http\Requests\Api\V1\Client\StoreNationalIdRequest as ClientStoreNationalIdRequest;

class StoreNationalIdRequest extends ClientStoreNationalIdRequest
{
    public function authorize(): bool
    {
        return true;
    }
}
