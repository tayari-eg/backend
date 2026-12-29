<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Http\Requests\Concerns\ValidatesOrderMessages;
use Illuminate\Foundation\Http\FormRequest;

class ListOrderMessagesRequest extends FormRequest
{
    use ValidatesOrderMessages;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->listMessagesRules();
    }
}
