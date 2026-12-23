<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Domains\Orders\Models\Order;
use App\Http\Requests\Api\V1\Client\Orders\StoreOrderRequest as ClientStoreOrderRequest;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

class StoreOrderRequest extends ClientStoreOrderRequest
{
    public function authorize(): Response
    {
        return Response::allow();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'sender_id' => ['required', 'integer'],
            ...parent::rules(),
        ];
    }

    /**
     * The sender must be able to send the order themselves.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->has('sender_id')) {
                return;
            }

            $sender = User::query()->customers()->find($this->input('sender_id'));

            if ($sender === null || $sender->isBlocked() || ! $sender->isBusiness()) {
                $validator->errors()->add('sender_id', __('admin.sender_not_found'));
            } elseif (Gate::forUser($sender)->denies('create', Order::class)) {
                $validator->errors()->add('sender_id', __('admin.sender_not_approved'));
            }
        }];
    }

    public function sender(): User
    {
        return User::query()->findOrFail((int) $this->validated('sender_id'));
    }
}
