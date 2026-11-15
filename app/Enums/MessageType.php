<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

enum MessageType: string
{
    use HasLabel;

    case Text = 'text';
    case Image = 'image';
    case Offer = 'offer';
    case System = 'system';
}
