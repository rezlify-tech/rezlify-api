<?php

namespace App\Support;

use App\Models\Site;
use Illuminate\Support\Str;

/**
 * The name in name.rezlify.com: 3 to 30 letters, numbers and hyphens, chosen by the business.
 * Our own addresses and words that could mislead people can never be taken.
 */
class SiteNames
{
    public const MIN = 3;

    public const MAX = 30;

    /** How long a name is held for someone who hasn't submitted their page yet. */
    public const HOLD_HOURS = 12;

    /** How long the old address forwards after a name change. */
    public const FORWARD_DAYS = 30;

    /** Never available: our own addresses, and words that pretend to be us or official. */
    public const RESERVED = [
        'www', 'meet', 'api', 'admin', 'radiustechdash', 'dashboard', 'app', 'apps', 'mail', 'email', 'smtp', 'imap', 'pop',
        'ftp', 'cdn', 'static', 'assets', 'img', 'images', 'media', 'files', 'uploads', 'storage', 'ws', 'reverb', 'socket',
        'help', 'support', 'contact', 'about', 'blog', 'news', 'status', 'docs', 'dev', 'staging', 'test', 'demo', 'beta',
        'pay', 'payment', 'payments', 'billing', 'checkout', 'wallet', 'bank', 'escrow', 'refund', 'refunds',
        'shop', 'shops', 'store', 'market', 'marketplace', 'hire', 'jobs', 'lawyers', 'sell', 'buy', 'orders', 'bookings',
        'account', 'accounts', 'login', 'signin', 'signup', 'register', 'auth', 'oauth', 'sso', 'verify', 'security',
        'rezlify', 'radius', 'radiustech', 'official', 'team', 'staff', 'moderator', 'mod', 'root', 'system', 'null', 'undefined',
        'site', 'sites', 'web', 'webpage', 'page', 'pages', 'go', 'link', 'links', 'feed', 'search', 'legal', 'terms', 'privacy',
    ];

    /** Lowercase and trimmed, as it's stored. */
    public static function clean(string $name): string
    {
        return Str::lower(trim($name));
    }

    /** Why this name can't be used, or null if it can (ignoring this site's own names). */
    public static function problem(string $name, ?Site $mine = null): ?string
    {
        $name = self::clean($name);

        if (strlen($name) < self::MIN || strlen($name) > self::MAX) {
            return 'Use '.self::MIN.' to '.self::MAX.' characters.';
        }
        if (! preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/', $name)) {
            return 'Use only letters, numbers and hyphens, starting and ending with a letter or number.';
        }
        if (str_contains($name, '--')) {
            return "Two hyphens in a row aren't allowed.";
        }
        if (in_array($name, self::RESERVED, true) || str_contains($name, 'rezlify')) {
            return "That name is reserved. Try another, e.g. your business name.";
        }

        $taken = Site::query()
            ->when($mine, fn ($q) => $q->whereKeyNot($mine->id))
            ->where(fn ($q) => $q
                ->where(fn ($n) => $n->where('name', $name)->where(fn ($h) => $h
                    // A held name that was never submitted frees up after the hold.
                    ->whereNotNull('submitted_at')->orWhereNotNull('published_at')
                    ->orWhereNull('name_held_until')->orWhere('name_held_until', '>', now())))
                ->orWhere('requested_name', $name)
                ->orWhere(fn ($p) => $p->where('previous_name', $name)->where('previous_name_until', '>', now())))
            ->exists();

        return $taken ? 'That name is taken. Try another.' : null;
    }
}
