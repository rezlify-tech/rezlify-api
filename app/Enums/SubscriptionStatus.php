<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

enum SubscriptionStatus: string
{
    use HasLabel;

    case Active = 'active';
    case PastDue = 'past_due';
    case Cancelled = 'cancelled';
    case Expired = 'expired';
}
