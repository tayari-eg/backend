<?php

namespace Tests\Feature\Domains\Orders;

use App\Contracts\WhatsAppSender;
use App\Domains\Accounts\Enums\Locale;
use App\Domains\Orders\Enums\OrderStatus;
use App\Domains\Orders\Models\Order;
use App\Domains\Tayars\Models\TayarProfile;
use App\Jobs\SendReceiverTrackingWhatsApp;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class SendReceiverTrackingWhatsAppTest extends TestCase
{
    use RefreshDatabase;

    private TayarProfile $tayar;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tayar = $this->onlineTayar(30.0450, 31.2360);
    }

    public function test_the_receiver_gets_the_template_with_the_order_code_the_business_name_and_the_token_and_the_time_is_stored(): void
    {
        $whatsApp = $this->fakeWhatsAppSender();
        $order = Order::factory()->pickedUpBy($this->tayar)->create(['receiver_phone' => '+201099999999']);

        (new SendReceiverTrackingWhatsApp($order->id))->handle($whatsApp);

        $this->assertCount(1, $whatsApp->messages);
        $this->assertSame([
            'to' => '+201099999999',
            'template' => config('tayari.whatsapp.tracking_template'),
            'language' => 'ar',
            'body' => [$order->code, $order->sender->businessProfile?->business_name ?? $order->sender->name],
            'url_button' => $order->tracking_token,
        ], $whatsApp->messages[0]);
        $this->assertNotNull($order->refresh()->whatsapp_sent_at);
    }

    public function test_the_template_language_follows_the_receivers_account_and_the_configured_codes(): void
    {
        config(['tayari.whatsapp.template_languages.en' => 'en_US']);
        $whatsApp = $this->fakeWhatsAppSender();
        $receiver = User::factory()->create(['locale' => Locale::En]);
        $order = Order::factory()->pickedUpBy($this->tayar)->create(['receiver_user_id' => $receiver->id]);

        (new SendReceiverTrackingWhatsApp($order->id))->handle($whatsApp);

        $this->assertSame('en_US', $whatsApp->messages[0]['language']);
    }

    public function test_it_is_sent_once_and_only_while_the_goods_are_with_the_tayar(): void
    {
        $whatsApp = $this->fakeWhatsAppSender();
        $accepted = Order::factory()->acceptedBy($this->tayar)->create();
        $delivered = Order::factory()->onTheWayWith($this->tayar)->create(['status' => OrderStatus::Delivered, 'delivered_at' => now()]);
        $pickedUp = Order::factory()->pickedUpBy($this->tayar)->create();

        (new SendReceiverTrackingWhatsApp($accepted->id))->handle($whatsApp);
        (new SendReceiverTrackingWhatsApp($delivered->id))->handle($whatsApp);
        (new SendReceiverTrackingWhatsApp(0))->handle($whatsApp);
        $this->assertSame([], $whatsApp->messages);
        $this->assertNull($accepted->refresh()->whatsapp_sent_at);

        (new SendReceiverTrackingWhatsApp($pickedUp->id))->handle($whatsApp);
        (new SendReceiverTrackingWhatsApp($pickedUp->id))->handle($whatsApp);
        $this->assertCount(1, $whatsApp->messages);
    }

    public function test_a_failed_send_stores_no_time_and_leaves_the_receivers_codes_alone(): void
    {
        $order = Order::factory()->pickedUpBy($this->tayar)->create();
        $this->sendReceiverCodes($order);
        $hashes = $order->refresh()->only(['delivery_code_hash', 'refusal_code_hash']);
        $whatsApp = $this->fakeWhatsAppSender(failing: true);

        try {
            (new SendReceiverTrackingWhatsApp($order->id))->handle($whatsApp);
            $this->fail('The send should have thrown.');
        } catch (RuntimeException) {
        }

        $order->refresh();
        $this->assertNull($order->whatsapp_sent_at);
        $this->assertSame($hashes, $order->only(['delivery_code_hash', 'refusal_code_hash']));
    }

    public function test_the_log_driver_also_stores_the_time(): void
    {
        $order = Order::factory()->pickedUpBy($this->tayar)->create();

        (new SendReceiverTrackingWhatsApp($order->id))->handle(app(WhatsAppSender::class));

        $this->assertNotNull($order->refresh()->whatsapp_sent_at);
    }
}
