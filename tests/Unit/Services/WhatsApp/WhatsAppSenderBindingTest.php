<?php

namespace Tests\Unit\Services\WhatsApp;

use App\Contracts\WhatsAppSender;
use App\Services\WhatsApp\LogWhatsAppSender;
use App\Services\WhatsApp\MetaCloudWhatsAppSender;
use InvalidArgumentException;
use Tests\TestCase;

class WhatsAppSenderBindingTest extends TestCase
{
    public function test_the_log_driver_is_the_default(): void
    {
        $this->assertSame('log', config('tayari.whatsapp.driver'));
        $this->assertInstanceOf(LogWhatsAppSender::class, app(WhatsAppSender::class));
    }

    public function test_the_meta_driver_sends_through_the_cloud_api_when_its_credentials_are_set(): void
    {
        config([
            'tayari.whatsapp.driver' => 'meta',
            'services.whatsapp.phone_number_id' => '1234567890',
            'services.whatsapp.access_token' => 'access-token',
        ]);

        $this->assertInstanceOf(MetaCloudWhatsAppSender::class, app(WhatsAppSender::class));
    }

    public function test_the_meta_driver_without_credentials_is_refused(): void
    {
        config(['tayari.whatsapp.driver' => 'meta', 'services.whatsapp.phone_number_id' => null, 'services.whatsapp.access_token' => null]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('WHATSAPP_PHONE_NUMBER_ID');

        app(WhatsAppSender::class);
    }

    public function test_an_unknown_driver_is_refused(): void
    {
        config(['tayari.whatsapp.driver' => 'carrier-pigeon']);

        $this->expectException(InvalidArgumentException::class);

        app(WhatsAppSender::class);
    }
}
