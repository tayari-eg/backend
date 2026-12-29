<?php

namespace Database\Factories;

use App\Domains\Accounts\Models\StaffNotification;
use App\Domains\Accounts\Models\UserNotification;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UserNotification>
 */
class UserNotificationFactory extends Factory
{
    /**
     * Define the model's default state: an unread automatic notification about an order.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'type' => 'order_accepted',
            'title' => ['ar' => 'طيار قبل طلبك', 'en' => 'A tayar accepted your order'],
            'body' => ['ar' => 'الطيار في الطريق', 'en' => 'The tayar is on the way'],
            'data' => ['order_id' => '15'],
        ];
    }

    public function read(): static
    {
        return $this->state(fn (array $attributes) => [
            'read_at' => now(),
        ]);
    }

    /**
     * A row of a staff notification: no text or data of its own.
     */
    public function fromStaff(?StaffNotification $staffNotification = null): static
    {
        return $this
            ->state(fn (array $attributes) => [
                'staff_notification_id' => $staffNotification ?? StaffNotification::factory(),
                'type' => StaffNotification::TYPE,
                'data' => null,
            ])
            // Setting a translatable attribute to null would store {"ar": null}.
            ->afterMaking(fn (UserNotification $notification) => $notification->setRawAttributes(['title' => null, 'body' => null] + $notification->getAttributes()));
    }
}
