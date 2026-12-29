<?php

namespace Database\Factories;

use App\Domains\Orders\Enums\OrderMessageSide;
use App\Domains\Orders\Models\Order;
use App\Domains\Orders\Models\OrderMessage;
use App\Domains\Tayars\Models\TayarProfile;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<OrderMessage>
 */
class OrderMessageFactory extends Factory
{
    /**
     * Define the model's default state: an unread message from the business of an accepted order.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => fn (): int => Order::factory()->acceptedBy(TayarProfile::factory()->approved()->create())->create()->id,
            'sender_side' => OrderMessageSide::Business,
            'sender_id' => function (array $attributes): int {
                $order = Order::query()->findOrFail($attributes['order_id']);

                return $attributes['sender_side'] === OrderMessageSide::Business ? $order->sender_id : (int) $order->tayar_id;
            },
            'body' => fake()->sentence(),
            'idempotency_key' => (string) Str::uuid(),
            'read_at' => null,
        ];
    }

    public function forOrder(Order $order): static
    {
        return $this->state(fn (array $attributes) => [
            'order_id' => $order->id,
        ]);
    }

    public function byTayar(): static
    {
        return $this->state(fn (array $attributes) => [
            'sender_side' => OrderMessageSide::Tayar,
        ]);
    }

    public function read(): static
    {
        return $this->state(fn (array $attributes) => [
            'read_at' => now(),
        ]);
    }
}
