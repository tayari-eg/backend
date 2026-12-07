<?php

namespace Tests\Feature\Api\V1\Public;

use App\Domains\Orders\Enums\OrderStatus;
use App\Domains\Orders\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class TrackingLookupTest extends TestCase
{
    use RefreshDatabase;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->order = Order::factory()->create(['code' => 'TY-7K3P9Q', 'receiver_phone' => '+201099991234']);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function lookup(array $body): TestResponse
    {
        return $this->postJson(route('api.v1.public.tracking.lookup'), $body);
    }

    public function test_the_order_code_and_the_last_four_phone_digits_give_only_the_tracking_token(): void
    {
        $this->lookup(['code' => 'TY-7K3P9Q', 'phone_last4' => '1234'])
            ->assertOk()
            ->assertExactJson(['data' => ['tracking_token' => $this->order->tracking_token]]);
    }

    public function test_the_code_is_accepted_as_people_type_it(): void
    {
        foreach (['ty-7k3p9q', '7K3P9Q', ' TY 7k3p9q ', 'ty7k3p9q'] as $typed) {
            $this->lookup(['code' => $typed, 'phone_last4' => '١٢٣٤'])->assertOk()->assertJsonPath('data.tracking_token', $this->order->tracking_token);
        }
    }

    public function test_a_wrong_code_and_wrong_digits_are_the_same_404(): void
    {
        $wrongDigits = $this->lookup(['code' => 'TY-7K3P9Q', 'phone_last4' => '9999'])->assertNotFound();
        $wrongCode = $this->lookup(['code' => 'TY-ABCDEF', 'phone_last4' => '1234'])->assertNotFound();

        $this->assertSame($wrongCode->json(), $wrongDigits->json());
        $this->assertStringNotContainsString($this->order->tracking_token, $wrongDigits->getContent());
    }

    public function test_malformed_input_is_a_validation_error(): void
    {
        $this->lookup(['code' => 'TY-7K3P9', 'phone_last4' => '1234'])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->lookup(['code' => 'TY-7K3P9O', 'phone_last4' => '1234'])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->lookup(['code' => 'TY-7K3P9Q', 'phone_last4' => '123'])->assertUnprocessable()->assertJsonValidationErrors('phone_last4');
        $this->lookup(['code' => ['x'], 'phone_last4' => ['x']])->assertUnprocessable()->assertJsonValidationErrors(['code', 'phone_last4']);
        $this->lookup([])->assertUnprocessable()->assertJsonValidationErrors(['code', 'phone_last4']);
    }

    public function test_an_ended_order_can_be_looked_up_only_for_the_configured_days(): void
    {
        $this->assertSame(1, config('tayari.tracking.lookup_days_after_end'));

        $this->order->forceFill(['status' => OrderStatus::Delivered, 'delivered_at' => now()->subHours(23)])->save();
        $this->lookup(['code' => 'TY-7K3P9Q', 'phone_last4' => '1234'])->assertOk();

        $this->order->forceFill(['delivered_at' => now()->subHours(25)])->save();
        $this->lookup(['code' => 'TY-7K3P9Q', 'phone_last4' => '1234'])->assertNotFound();

        $cancelled = Order::factory()->create(['code' => 'TY-CCCCCC', 'receiver_phone' => '+201099991234', 'status' => OrderStatus::Cancelled, 'cancelled_at' => now()->subHours(25)]);
        $this->lookup(['code' => $cancelled->code, 'phone_last4' => '1234'])->assertNotFound();
    }

    public function test_an_old_order_that_is_still_active_can_be_looked_up(): void
    {
        $this->order->forceFill(['created_at' => now()->subDays(30), 'updated_at' => now()->subDays(30)])->save();

        $this->lookup(['code' => 'TY-7K3P9Q', 'phone_last4' => '1234'])->assertOk();
    }

    public function test_tries_are_limited_per_order_code_whatever_the_digits(): void
    {
        config(['tayari.tracking.lookup_requests_per_code_per_day' => 2, 'tayari.tracking.lookup_requests_per_minute' => 100]);

        $this->lookup(['code' => 'TY-7K3P9Q', 'phone_last4' => '0001'])->assertNotFound();
        $this->lookup(['code' => 'ty-7k3p9q', 'phone_last4' => '0002'])->assertNotFound();
        $this->lookup(['code' => '7K3P9Q', 'phone_last4' => '1234'])->assertTooManyRequests();

        $this->travel(23)->hours();
        $this->lookup(['code' => 'TY-7K3P9Q', 'phone_last4' => '1234'])->assertTooManyRequests();
        $this->travel(2)->hours();
        $this->lookup(['code' => 'TY-7K3P9Q', 'phone_last4' => '1234'])->assertOk();

        $other = Order::factory()->create(['code' => 'TY-BBBBBB', 'receiver_phone' => '+201099995678']);
        $this->lookup(['code' => $other->code, 'phone_last4' => '5678'])->assertOk();
    }

    public function test_tries_are_limited_per_ip(): void
    {
        config(['tayari.tracking.lookup_requests_per_minute' => 2, 'tayari.tracking.lookup_requests_per_code_per_day' => 100]);

        $this->lookup(['code' => 'TY-AAAAAA', 'phone_last4' => '1234'])->assertNotFound();
        $this->lookup(['code' => 'TY-BBBBBB', 'phone_last4' => '1234'])->assertNotFound();
        $this->lookup(['code' => 'TY-CCCCCC', 'phone_last4' => '1234'])->assertTooManyRequests();
    }
}
