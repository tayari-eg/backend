<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Domains\Incentives\Models\TayarRank;
use App\Http\Requests\Concerns\ValidatesUniqueTranslatedNames;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreTayarRankRequest extends FormRequest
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
            'code' => ['required', 'string', 'max:32', 'regex:/^[a-z][a-z0-9_]*$/', Rule::unique(TayarRank::class, 'code')],
            ...$this->uniqueTranslatedNameRules('required', TayarRank::class, 'admin.tayar_rank_name_taken'),
            'min_delivered_orders_30d' => ['required', 'integer', 'min:0', 'max:100000'],
            'min_rating' => ['sometimes', 'nullable', 'decimal:0,2', 'min:1', 'max:5'],
            'color' => ['required', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
        ];
    }

    /**
     * The new rank goes on top, so it needs at least what the current top rank needs; no rating needed counts as 0.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $top = TayarRank::query()->orderByDesc('level')->first();

            if ($top === null) {
                return;
            }

            foreach (['min_delivered_orders_30d', 'min_rating'] as $field) {
                if ($validator->errors()->has($field)) {
                    continue;
                }

                if ($top->needsMoreThan($field, $this->input($field))) {
                    $validator->errors()->add($field, __('admin.tayar_rank_below_previous', ['rank' => $top->getTranslation('name', app()->getLocale())]));
                }
            }
        }];
    }
}
