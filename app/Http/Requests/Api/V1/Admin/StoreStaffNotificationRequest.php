<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Domains\Accounts\Enums\NotificationAudience;
use App\Domains\Accounts\Enums\UserStatus;
use App\Http\Requests\Concerns\ValidatesNotificationText;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreStaffNotificationRequest extends FormRequest
{
    use ValidatesNotificationText;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $forOneUser = 'audience,'.NotificationAudience::User->value;

        return [
            'idempotency_key' => ['required', 'uuid'],
            'audience' => ['required', Rule::enum(NotificationAudience::class)],
            'user_id' => [
                'bail',
                "required_if:{$forOneUser}",
                "prohibited_unless:{$forOneUser}",
                'integer',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (User::query()->customers()->whereKey($value)->where('status', UserStatus::Active)->doesntExist()) {
                        $fail('admin.notification_recipient_invalid')->translate();
                    }
                },
            ],
            ...$this->notificationTextRules('required'),
        ];
    }

    public function idempotencyKey(): string
    {
        return strtolower((string) $this->validated('idempotency_key'));
    }

    public function audience(): NotificationAudience
    {
        return NotificationAudience::from($this->validated('audience'));
    }

    public function recipientId(): ?int
    {
        return $this->audience() === NotificationAudience::User ? (int) $this->validated('user_id') : null;
    }
}
