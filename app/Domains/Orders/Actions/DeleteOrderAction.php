<?php

namespace App\Domains\Orders\Actions;

use App\Domains\Orders\Enums\OfferStatus;
use App\Domains\Orders\Models\Order;
use App\Domains\Orders\Models\OrderOffer;
use App\Domains\Wallet\Models\WalletTransaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DeleteOrderAction
{
    /**
     * Soft deletes an order no tayar ever accepted, and withdraws its open offers. Who deleted it is kept on the status
     * history.
     *
     * @throws ValidationException (errors.order) when a tayar accepted the order or it moved money
     */
    public function handle(Order $order, User $actor): void
    {
        DB::transaction(function () use ($order, $actor): void {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($order->tayar_id !== null || WalletTransaction::query()->where('order_id', $order->id)->exists()) {
                throw ValidationException::withMessages(['order' => __('orders.cannot_delete')]);
            }

            // Bulk update: Offered is the only non-final offer status, so every matched row may move to Withdrawn.
            OrderOffer::query()
                ->where('order_id', $order->id)
                ->where('status', OfferStatus::Offered)
                ->update(['status' => OfferStatus::Withdrawn, 'updated_at' => now()]);

            $order->statusHistories()->create([
                'from_status' => $order->status,
                'to_status' => $order->status,
                'changed_by' => $actor->id,
                'note' => 'Deleted',
            ]);

            $order->delete();
        });
    }
}
