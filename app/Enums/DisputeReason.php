<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

enum DisputeReason: string
{
    use HasLabel;

    case NotReceived = 'not_received';
    case NotAsDescribed = 'not_as_described';
    case Damaged = 'damaged';
    case Fake = 'fake';
    case Other = 'other';
}
