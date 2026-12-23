<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Http\Requests\Api\V1\Client\StoreTayarDocumentRequest as ClientStoreTayarDocumentRequest;

class StoreTayarDocumentRequest extends ClientStoreTayarDocumentRequest
{
    public function authorize(): bool
    {
        return true;
    }
}
