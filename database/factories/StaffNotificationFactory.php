<?php

namespace Database\Factories;

use App\Domains\Accounts\Enums\NotificationAudience;
use App\Domains\Accounts\Models\StaffNotification;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<StaffNotification>
 */
class StaffNotificationFactory extends Factory
{
    /**
     * Define the model's default state: a notification to everyone that is not sent yet.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'created_by' => User::factory(),
            'idempotency_key' => (string) Str::uuid(),
            'audience' => NotificationAudience::All,
            'title' => ['ar' => 'عنوان الرسالة', 'en' => 'Message title'],
            'body' => ['ar' => 'نص الرسالة', 'en' => 'Message body'],
        ];
    }

    public function toUser(User $user): static
    {
        return $this->state(fn (array $attributes) => [
            'audience' => NotificationAudience::User,
            'user_id' => $user->id,
        ]);
    }

    public function sent(int $recipientsCount = 1): static
    {
        return $this->state(fn (array $attributes) => [
            'recipients_count' => $recipientsCount,
            'sent_at' => now(),
        ]);
    }
}
