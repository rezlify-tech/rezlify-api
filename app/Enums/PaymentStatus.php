<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

enum PaymentStatus: string
{
    use HasLabel;

    case Pending = 'pending';
    case Successful = 'successful';
    case Failed = 'failed';
    case Expired = 'expired';
}
