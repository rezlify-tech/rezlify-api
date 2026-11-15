<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

enum DisputeStatus: string
{
    use HasLabel;

    case Open = 'open';
    case UnderReview = 'under_review';
    case ResolvedBuyer = 'resolved_buyer';
    case ResolvedSeller = 'resolved_seller';
    case ResolvedSplit = 'resolved_split';
}
