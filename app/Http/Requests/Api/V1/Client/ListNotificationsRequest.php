<?php

namespace App\Http\Requests\Api\V1\Client;

use App\Http\Requests\Concerns\PaginatesResults;
use Illuminate\Foundation\Http\FormRequest;

class ListNotificationsRequest extends FormRequest
{
    use PaginatesResults;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Query strings send booleans as text. Only true filters.
            'unread' => ['sometimes', 'in:true,false,1,0'],
            'cursor' => ['sometimes', 'string', 'max:1000'],
            ...$this->paginationRules(),
        ];
    }
}
