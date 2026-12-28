<?php

namespace App\Support;

use App\Models\Listing;
use App\Services\Payments\Paystack;
use Illuminate\Support\Facades\DB;

/** What makes a property ad different: its total cost, the fee to post it, and its price period. */
class Property
{
    public const ROOT = 'property';

    /** Days a poster has to answer "still available?" before the ad is hidden. */
    public const GRACE_DAYS = 5;

    public const FEES = ['agency_fee', 'agreement_fee', 'caution_fee', 'service_charge'];

    public static function isCategory(string $slug): bool
    {
        return DB::table('categories as c')->join('categories as p', 'p.id', '=', 'c.parent_id')
            ->where('c.slug', $slug)->where('p.slug', self::ROOT)->exists();
    }

    public static function is(Listing $listing): bool
    {
        $listing->loadMissing('category');

        return self::isCategory((string) $listing->category->slug);
    }

    /** Rent or price plus every fee, in kobo. */
    public static function total(Listing $listing): int
    {
        $fees = 0;
        foreach (self::FEES as $key) {
            $fees += max(0, (int) ($listing->specs[$key] ?? 0));
        }

        return (int) $listing->price + $fees * 100;
    }

    /** What posting one costs in naira, or 0 when it is free. */
    public static function postingFee(): int
    {
        return Paystack::enabled() ? (int) AppSettings::get('property_upload_fee_naira') : 0;
    }

    /** "year", "night" or null when the price is paid once. */
    public static function priceUnit(string $slug): ?string
    {
        return match ($slug) {
            'house-rent', 'shop-office', 'roommate' => 'year',
            'short-let' => 'night',
            default => null,
        };
    }
}
