<?php

namespace App\Domains\Accounts\Enums;

enum NotificationAudience: string
{
    case User = 'user';
    case Businesses = 'businesses';
    case Tayars = 'tayars';
    case All = 'all';
}
