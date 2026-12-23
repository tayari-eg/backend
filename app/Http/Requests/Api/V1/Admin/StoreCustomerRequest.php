<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Domains\Accounts\Enums\Locale;
use App\Domains\Accounts\Enums\RegisterAs;
use App\Http\Requests\Concerns\NormalizesPhoneNumber;
use App\Rules\EgyptianMobileNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class StoreCustomerRequest extends FormRequest
{
    use NormalizesPhoneNumber;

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
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['bail', 'required', 'string', new EgyptianMobileNumber, Rule::unique('users', 'phone')],
            'email' => ['sometimes', 'nullable', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => ['required', 'string', 'max:64', 'confirmed', Password::min(8)],
            'password_confirmation' => ['required', 'string', 'max:64'],
            'register_as' => ['required', Rule::enum(RegisterAs::class)],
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

    public function registerAs(): RegisterAs
    {
        return RegisterAs::from($this->validated('register_as'));
    }

    public function userLocale(): Locale
    {
        return Locale::from($this->validated('locale', Locale::Ar->value));
    }
}
