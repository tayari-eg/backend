<?php

namespace Tests\Unit\Services\WhatsApp;

use App\Domains\Accounts\Data\PhoneNumber;
use App\Services\WhatsApp\LogWhatsAppSender;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class LogWhatsAppSenderTest extends TestCase
{
    public function test_it_writes_the_parameters_in_testing(): void
    {
        Log::spy();

        (new LogWhatsAppSender)->sendTemplate(PhoneNumber::from('01012345678'), 'order_on_the_way', 'ar', ['TY-7K3P9Q', 'Cairo Books'], 'secret-token');

        Log::shouldHaveReceived('info')->once()->with('WhatsApp sent', [
            'to' => '+201012345678',
            'template' => 'order_on_the_way',
            'language' => 'ar',
            'body' => ['TY-7K3P9Q', 'Cairo Books'],
            'url_button' => 'secret-token',
        ]);
    }

    public function test_it_redacts_the_parameters_outside_local_and_testing(): void
    {
        Log::spy();
        $this->app['env'] = 'production';

        (new LogWhatsAppSender)->sendTemplate(PhoneNumber::from('01012345678'), 'order_on_the_way', 'ar', ['TY-7K3P9Q', 'Cairo Books'], 'secret-token');

        Log::shouldHaveReceived('info')->once()->with('WhatsApp sent', [
            'to' => '+201012345678',
            'template' => 'order_on_the_way',
            'language' => 'ar',
            'body' => '[redacted]',
            'url_button' => '[redacted]',
        ]);
    }
}
