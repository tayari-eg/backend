<?php

namespace App\Http\Requests\Api\V1\Tayar;

use App\Http\Requests\Concerns\ValidatesOrderMessages;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class ListOrderMessagesRequest extends FormRequest
{
    use ValidatesOrderMessages;

    public function authorize(): bool
    {
        return Gate::forUser($this->user())->allows('viewAsTayar', $this->route('order'));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->listMessagesRules();
    }
}
