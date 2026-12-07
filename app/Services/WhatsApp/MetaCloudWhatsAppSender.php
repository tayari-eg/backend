<?php

namespace App\Services\WhatsApp;

use App\Contracts\WhatsAppSender;
use App\Domains\Accounts\Data\PhoneNumber;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Sends template messages through Meta's WhatsApp Cloud API.
 */
class MetaCloudWhatsAppSender implements WhatsAppSender
{
    private const int TIMEOUT_SECONDS = 10;

    private const int CONNECT_TIMEOUT_SECONDS = 5;

    public function __construct(
        private readonly string $phoneNumberId,
        #[\SensitiveParameter] private readonly string $accessToken,
        private readonly string $graphVersion,
    ) {}

    public function sendTemplate(PhoneNumber $to, string $template, string $language, array $bodyParameters, #[\SensitiveParameter] ?string $urlButtonParameter = null): void
    {
        $components = [];

        if ($bodyParameters !== []) {
            $components[] = [
                'type' => 'body',
                // Meta rejects a parameter with a new line, a tab or more than four spaces in a row.
                'parameters' => array_map(fn (string $text): array => ['type' => 'text', 'text' => Str::squish($text)], $bodyParameters),
            ];
        }

        if ($urlButtonParameter !== null) {
            $components[] = [
                'type' => 'button',
                'sub_type' => 'url',
                'index' => '0',
                'parameters' => [['type' => 'text', 'text' => $urlButtonParameter]],
            ];
        }

        Http::withToken($this->accessToken)
            ->timeout(self::TIMEOUT_SECONDS)
            ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
            ->post("https://graph.facebook.com/{$this->graphVersion}/{$this->phoneNumberId}/messages", [
                'messaging_product' => 'whatsapp',
                'to' => ltrim($to->value, '+'),
                'type' => 'template',
                'template' => [
                    'name' => $template,
                    'language' => ['code' => $language],
                    'components' => $components,
                ],
            ])
            ->throw();
    }
}
