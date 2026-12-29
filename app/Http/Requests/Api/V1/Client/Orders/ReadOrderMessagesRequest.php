<?php

namespace App\Http\Requests\Api\V1\Client\Orders;

use App\Http\Requests\Concerns\ValidatesOrderMessages;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class ReadOrderMessagesRequest extends FormRequest
{
    use ValidatesOrderMessages;

    public function authorize(): bool
    {
        return Gate::forUser($this->user())->allows('view', $this->route('order'));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->readMessagesRules();
    }
}
