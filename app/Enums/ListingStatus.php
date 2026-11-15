<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

enum ListingStatus: string
{
    use HasLabel;

    case Draft = 'draft';
    case PendingReview = 'pending_review';
    case Active = 'active';
    case Sold = 'sold';
    case Paused = 'paused';
    case Rejected = 'rejected';
    case Removed = 'removed';
}
