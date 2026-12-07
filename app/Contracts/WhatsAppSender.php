<?php

namespace App\Contracts;

use App\Domains\Accounts\Data\PhoneNumber;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;

interface WhatsAppSender
{
    /**
     * Sends an approved template message. The button parameter is the end of the template's URL button.
     *
     * @param  list<string>  $bodyParameters
     *
     * @throws RequestException|ConnectionException when the message could not be sent
     */
    public function sendTemplate(PhoneNumber $to, string $template, string $language, array $bodyParameters, #[\SensitiveParameter] ?string $urlButtonParameter = null): void;
}
