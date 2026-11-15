<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

enum ListingCondition: string
{
    use HasLabel;

    case BrandNew = 'brand_new';
    case ForeignUsed = 'foreign_used';
    case NigerianUsed = 'nigerian_used';
    case Refurbished = 'refurbished';
    case Faulty = 'faulty';

    public function label(): string
    {
        return match ($this) {
            self::BrandNew => 'Brand new',
            self::ForeignUsed => 'Foreign used (UK/US)',
            self::NigerianUsed => 'Nigerian used',
            self::Refurbished => 'Refurbished',
            self::Faulty => 'Faulty (for parts)',
        };
    }
}
