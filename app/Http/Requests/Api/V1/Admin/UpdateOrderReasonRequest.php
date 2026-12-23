<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Domains\Orders\Models\OrderReason;
use App\Http\Requests\Concerns\ValidatesUniqueTranslatedNames;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;

class UpdateOrderReasonRequest extends FormRequest
{
    use ValidatesUniqueTranslatedNames;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * Send only the fields that change; a name always needs both languages. The type never changes.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $reason = $this->route('orderReason');

        return [
            ...$this->uniqueTranslatedNameRules('sometimes', OrderReason::class, 'admin.order_reason_name_taken', $reason?->id, fn (Builder $query) => $query->where('type', $reason?->type)),
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:65535'],
        ];
    }
}
