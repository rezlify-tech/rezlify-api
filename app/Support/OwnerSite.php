<?php

namespace App\Support;

use App\Models\Shop;
use App\Models\Site;
use Illuminate\Http\Request;

/**
 * Which of the signed-in owner's websites a request is about. A business can have several, so the app says which
 * one in an "X-Site" header (or ?site=). With none given it is the oldest, so older apps keep working.
 */
class OwnerSite
{
    public static function shop(Request $request): Shop
    {
        $shop = Shop::query()->where('user_id', $request->user()->id)->first();
        abort_unless($shop, 404, 'Set up your business page first.');

        return $shop;
    }

    public static function resolve(Request $request): Site
    {
        $shop = self::shop($request);
        $id = $request->header('X-Site') ?: $request->query('site');

        $site = $id
            ? $shop->sites()->whereKey((string) $id)->first()
            : $shop->sites()->first();
        abort_unless($site, 404, $id ? 'That website was not found.' : 'Start your website first.');

        return $site;
    }
}
