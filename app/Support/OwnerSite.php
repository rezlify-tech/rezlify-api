<?php

namespace App\Support;

use App\Models\Shop;
use App\Models\Site;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Which of the signed-in person's websites a request is about. A person can have several, so the app says which
 * one in an "X-Site" header (or ?site=). With none given it is the oldest, so older apps keep working.
 * Websites belong to the account. A business page is not needed.
 */
class OwnerSite
{
    /** Every website this person owns, oldest first. */
    public static function sites(Request $request): Builder
    {
        return Site::query()->where('user_id', $request->user()->id)->orderBy('created_at')->orderBy('id');
    }

    /** The business page the person has, if any. Only used to link a new website to it. */
    public static function shop(Request $request): ?Shop
    {
        return Shop::query()->where('user_id', $request->user()->id)->first();
    }

    public static function resolve(Request $request): Site
    {
        $id = $request->header('X-Site') ?: $request->query('site');

        $site = $id
            ? self::sites($request)->whereKey((string) $id)->first()
            : self::sites($request)->first();
        abort_unless($site, 404, $id ? 'That website was not found.' : 'Start your website first.');

        return $site;
    }
}
