<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Domains\Accounts\Enums\Locale;
use App\Http\Requests\Concerns\NormalizesPhoneNumber;
use App\Rules\EgyptianMobileNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCustomerRequest extends FormRequest
{
    use NormalizesPhoneNumber;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * Send only the fields that change. The account type and the password never change here.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'phone' => ['bail', 'sometimes', 'string', new EgyptianMobileNumber, Rule::unique('users', 'phone')->ignore($this->route('customer'))],
            'email' => ['sometimes', 'nullable', 'email', 'max:255', Rule::unique('users', 'email')->ignore($this->route('customer'))],
            'locale' => ['sometimes', Rule::enum(Locale::class)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'phone.unique' => __('admin.phone_belongs_to_account'),
        ];
    }
}
