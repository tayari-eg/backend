<?php

namespace Tests\Unit\Services\WhatsApp;

use App\Domains\Accounts\Data\PhoneNumber;
use App\Services\WhatsApp\MetaCloudWhatsAppSender;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MetaCloudWhatsAppSenderTest extends TestCase
{
    private function sender(): MetaCloudWhatsAppSender
    {
        return new MetaCloudWhatsAppSender('1234567890', 'access-token', 'v24.0');
    }

    public function test_it_posts_the_template_with_the_body_values_and_the_url_button_to_the_phone_number(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.1']]])]);

        $this->sender()->sendTemplate(PhoneNumber::from('01012345678'), 'order_on_the_way', 'ar', ['TY-7K3P9Q', "Cairo\n  Books"], 'tracking-token');

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://graph.facebook.com/v24.0/1234567890/messages'
            && $request->hasHeader('Authorization', 'Bearer access-token')
            && $request->data() === [
                'messaging_product' => 'whatsapp',
                'to' => '201012345678',
                'type' => 'template',
                'template' => [
                    'name' => 'order_on_the_way',
                    'language' => ['code' => 'ar'],
                    'components' => [
                        ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'TY-7K3P9Q'], ['type' => 'text', 'text' => 'Cairo Books']]],
                        ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => 'tracking-token']]],
                    ],
                ],
            ]);
    }

    public function test_a_template_without_a_button_sends_only_the_body(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.1']]])]);

        $this->sender()->sendTemplate(PhoneNumber::from('01012345678'), 'plain', 'en', ['TY-7K3P9Q']);

        Http::assertSent(fn (Request $request): bool => $request->data()['template']['components'] === [
            ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'TY-7K3P9Q']]],
        ]);
    }

    public function test_an_error_from_meta_throws_so_the_job_retries(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Template name does not exist', 'code' => 132001]], 404)]);

        $this->expectException(RequestException::class);

        $this->sender()->sendTemplate(PhoneNumber::from('01012345678'), 'missing', 'ar', ['TY-7K3P9Q'], 'tracking-token');
    }
}
