<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Http\Requests\Api\V1\Client\StoreBusinessDocumentRequest as ClientStoreBusinessDocumentRequest;

class StoreBusinessDocumentRequest extends ClientStoreBusinessDocumentRequest
{
    public function authorize(): bool
    {
        return true;
    }
}
