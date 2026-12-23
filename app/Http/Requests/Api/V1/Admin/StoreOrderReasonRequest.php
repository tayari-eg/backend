<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Domains\Orders\Enums\OrderReasonType;
use App\Domains\Orders\Models\OrderReason;
use App\Http\Requests\Concerns\ValidatesUniqueTranslatedNames;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreOrderReasonRequest extends FormRequest
{
    use ValidatesUniqueTranslatedNames;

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
            'type' => ['required', Rule::enum(OrderReasonType::class)],
            ...$this->uniqueTranslatedNameRules('required', OrderReason::class, 'admin.order_reason_name_taken', scope: fn (Builder $query) => $query->where('type', $this->input('type'))),
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:65535'],
        ];
    }

    public function type(): OrderReasonType
    {
        return OrderReasonType::from($this->validated('type'));
    }
}
