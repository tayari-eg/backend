<?php

namespace App\Services\WhatsApp;

use App\Contracts\WhatsAppSender;
use App\Domains\Accounts\Data\PhoneNumber;
use Illuminate\Support\Facades\Log;

/**
 * Stand-in until the WhatsApp account is ready. The button parameter is a tracking token, so the parameters are only
 * written in local and testing.
 */
class LogWhatsAppSender implements WhatsAppSender
{
    public function sendTemplate(PhoneNumber $to, string $template, string $language, array $bodyParameters, #[\SensitiveParameter] ?string $urlButtonParameter = null): void
    {
        $showParameters = app()->environment(['local', 'testing']);

        Log::info('WhatsApp sent', [
            'to' => $to->value,
            'template' => $template,
            'language' => $language,
            'body' => $showParameters ? $bodyParameters : '[redacted]',
            'url_button' => $showParameters ? $urlButtonParameter : '[redacted]',
        ]);
    }
}
