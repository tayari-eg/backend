<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Http\Requests\Api\V1\Client\StoreVehicleDocumentRequest as ClientStoreVehicleDocumentRequest;

class StoreVehicleDocumentRequest extends ClientStoreVehicleDocumentRequest
{
    public function authorize(): bool
    {
        return true;
    }
}
