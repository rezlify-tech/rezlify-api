<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

enum VerificationStatus: string
{
    use HasLabel;

    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
}
