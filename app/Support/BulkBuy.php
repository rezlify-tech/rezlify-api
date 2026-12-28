<?php

namespace App\Support;

use App\Models\Listing;
use Illuminate\Support\Facades\DB;

/** How many of one ad a buyer can order at once. Building materials are bought by the hundred. */
class BulkBuy
{
    public const USUAL = 20;

    public const BULK = 5000;

    public static function is(Listing $listing): bool
    {
        return DB::table('categories as c')->join('categories as p', 'p.id', '=', 'c.parent_id')
            ->where('c.id', $listing->category_id)->where('p.slug', 'building-materials')->exists();
    }

    public static function limit(Listing $listing): int
    {
        return self::is($listing) ? self::BULK : self::USUAL;
    }
}
