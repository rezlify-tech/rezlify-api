<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

enum CallStatus: string
{
    use HasLabel;

    case Ringing = 'ringing';
    case Active = 'active';
    case Ended = 'ended';
    case Missed = 'missed';
    case Declined = 'declined';
    case Cancelled = 'cancelled';
    case Failed = 'failed';

    public function isOpen(): bool
    {
        return in_array($this, [self::Ringing, self::Active], true);
    }
}
