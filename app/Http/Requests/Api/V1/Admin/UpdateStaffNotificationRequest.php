<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Http\Requests\Concerns\ValidatesNotificationText;
use Illuminate\Foundation\Http\FormRequest;

class UpdateStaffNotificationRequest extends FormRequest
{
    use ValidatesNotificationText;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * Send only the fields that change; each always needs both languages. The audience and user never change.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->notificationTextRules('sometimes');
    }
}
