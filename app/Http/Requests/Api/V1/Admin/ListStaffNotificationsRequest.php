<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Domains\Accounts\Enums\NotificationAudience;
use App\Http\Requests\Concerns\PaginatesResults;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListStaffNotificationsRequest extends FormRequest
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
            'audience' => ['sometimes', Rule::enum(NotificationAudience::class)],
            ...$this->paginationRules(),
        ];
    }

    public function audience(): ?NotificationAudience
    {
        return NotificationAudience::tryFrom((string) $this->validated('audience'));
    }
}
