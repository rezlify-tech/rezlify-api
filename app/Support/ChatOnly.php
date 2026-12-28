<?php

namespace App\Support;

use App\Models\Listing;
use Illuminate\Support\Facades\DB;

/** Ads that take no payment on Rezlify: buyers chat or call, and see the thing first. */
class ChatOnly
{
    /** Top categories whose sub-categories are all chat only. */
    public const ROOTS = ['vehicles', 'property'];

    public static function is(Listing $listing): bool
    {
        // Asked for every card in a list, so the ids are looked up once per request.
        if (! app()->bound('chat-only.categories')) {
            app()->instance('chat-only.categories', DB::table('categories as c')->join('categories as p', 'p.id', '=', 'c.parent_id')
                ->whereIn('p.slug', self::ROOTS)->pluck('c.id')->map(fn ($id) => (int) $id)->all());
        }

        return in_array((int) $listing->category_id, app('chat-only.categories'), true);
    }
}
