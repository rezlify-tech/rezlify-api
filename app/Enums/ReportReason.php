<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

enum ReportReason: string
{
    use HasLabel;

    case Scam = 'scam';
    case FakeItem = 'fake_item';
    case Prohibited = 'prohibited';
    case WrongCategory = 'wrong_category';
    case Offensive = 'offensive';
    case Other = 'other';
}
