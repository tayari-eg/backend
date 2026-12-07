<?php

namespace App\Http\Requests\Api\V1\Public;

use App\Domains\Accounts\Data\PhoneNumber;
use App\Domains\Orders\Models\Order;
use Illuminate\Foundation\Http\FormRequest;

class LookupTrackingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $code = $this->input('code');
        $phoneLastFour = $this->input('phone_last4');

        $this->merge([
            'code' => Order::normalizeCode($code) ?? $code,
            'phone_last4' => is_string($phoneLastFour) ? trim(PhoneNumber::westernDigits($phoneLastFour)) : $phoneLastFour,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'regex:'.Order::CODE_REGEX],
            'phone_last4' => ['required', 'string', 'regex:/^[0-9]{4}$/'],
        ];
    }
}
