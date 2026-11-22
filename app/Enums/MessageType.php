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

    /** A quote card in a project chat (meta: bookingId and a snapshot of the price). */
    case Quote = 'quote';

    /** A video meeting card in a project chat (meta: code, title, scheduledFor). */
    case Meeting = 'meeting';
}
