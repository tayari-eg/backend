<?php

namespace App\Domains\Orders\Actions;

use App\Domains\Catalog\Models\Category;
use App\Domains\Orders\Enums\OfferStatus;
use App\Domains\Orders\Enums\OrderStatus;
use App\Domains\Orders\Enums\ShippingPaidBy;
use App\Domains\Orders\Events\OrderUpdated;
use App\Domains\Orders\Models\Order;
use App\Domains\Orders\Models\OrderOffer;
use App\Domains\Pricing\Actions\CalculateShippingFeeAction;
use App\Domains\Pricing\Data\GeoPoint;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UpdateOrderAction
{
    /**
     * Changing one of these prices the order again.
     *
     * @var list<string>
     */
    public const array PRICED_ATTRIBUTES = ['category_id', 'pickup_lat', 'pickup_lng', 'dropoff_lat', 'dropoff_lng'];

    public function __construct(private CalculateShippingFeeAction $calculateShippingFee) {}

    /**
     * Staff change an order no tayar accepted yet. A new route or category is priced again, at the fee staff saw. The
     * open offers showed the old details, so they are withdrawn, the search time starts again, and OrderUpdated starts
     * a new round. The change is kept on the status history. Nothing happens when no value really changes. Amounts and
     * coordinates arrive as decimal strings.
     *
     * @param  array{category_id?: int, details?: string|null, pickup_address?: string, pickup_lat?: string, pickup_lng?: string, pickup_contact_phone?: string|null, dropoff_address?: string, dropoff_lat?: string, dropoff_lng?: string, receiver_name?: string, receiver_phone?: string, goods_value?: string, shipping_paid_by?: string, shipping_fee?: string}  $attributes
     *
     * @throws ValidationException when a tayar accepted the order or it ended (errors.status), the route can't be priced, or the fee changed (errors.shipping_fee)
     */
    public function handle(Order $order, array $attributes, User $actor): Order
    {
        return DB::transaction(function () use ($order, $attributes, $actor): Order {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($order->status !== OrderStatus::LookingForTayar) {
                throw ValidationException::withMessages(['status' => __('orders.cannot_edit')]);
            }

            $previousShippingFee = $order->shipping_fee;
            $order->fill(Arr::except($attributes, 'shipping_fee'));

            if ($order->isDirty('receiver_phone')) {
                $order->receiver_user_id = User::query()->where('phone', $order->receiver_phone)->value('id');
            }

            if ($order->isDirty(self::PRICED_ATTRIBUTES)) {
                $this->reprice($order, $attributes['shipping_fee'] ?? null);
            }

            $goodsValue = BigDecimal::of($order->goods_value);
            $order->amount_to_collect = (string) ($order->shipping_paid_by === ShippingPaidBy::Receiver
                ? $goodsValue->plus($order->shipping_fee)
                : $goodsValue)->toScale(2);

            if (! $order->isDirty()) {
                return $order;
            }

            $changedFields = array_values(array_intersect(array_keys($attributes), array_keys($order->getDirty())));

            $order->forceFill(['price_accepted_at' => now()])->save();

            $order->statusHistories()->create([
                'from_status' => $order->status,
                'to_status' => $order->status,
                'changed_by' => $actor->id,
                'note' => 'Edited: '.implode(', ', $changedFields),
            ]);

            // Bulk update: Offered is the only non-final offer status, so every matched row may move to Withdrawn.
            OrderOffer::query()
                ->where('order_id', $order->id)
                ->where('status', OfferStatus::Offered)
                ->update(['status' => OfferStatus::Withdrawn, 'updated_at' => now()]);

            OrderUpdated::dispatch($order, $previousShippingFee);

            return $order;
        });
    }

    private function reprice(Order $order, ?string $shippingFee): void
    {
        $quote = $this->calculateShippingFee->handle(
            new GeoPoint((string) $order->pickup_lat, (string) $order->pickup_lng),
            new GeoPoint((string) $order->dropoff_lat, (string) $order->dropoff_lng),
            Category::query()->findOrFail($order->category_id),
        );

        if ($shippingFee === null || ! $quote->shippingFee->isEqualTo($shippingFee)) {
            throw ValidationException::withMessages(['shipping_fee' => __('orders.price_changed', ['fee' => (string) $quote->shippingFee])]);
        }

        $order->fill($quote->toOrderAttributes());
    }
}
