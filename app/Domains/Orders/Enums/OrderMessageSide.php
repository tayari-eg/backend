<?php

namespace App\Domains\Orders\Enums;

use App\Domains\Accounts\Enums\AppMode;

/**
 * Who wrote a chat message: the business that sent the order, or its tayar.
 */
enum OrderMessageSide: string
{
    case Business = 'business';
    case Tayar = 'tayar';

    public function other(): self
    {
        return $this === self::Business ? self::Tayar : self::Business;
    }

    /**
     * The side of the app that shows this party's orders.
     */
    public function appMode(): AppMode
    {
        return $this === self::Business ? AppMode::Client : AppMode::Tayar;
    }
}
