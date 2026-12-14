<?php

namespace App\Support;

use App\Models\Site;
use App\Models\User;

/**
 * The rules for putting a website live: the price, how long it lasts, who publishes free, and how many websites
 * an account can have. Prices are in naira here and in kobo where money moves.
 */
class PublishingAccess
{
    /** The starting price in naira. The real price is set by an admin in Settings: use priceNaira(). */
    public const PRICE = 9800;

    /** How long one payment keeps a website live. */
    public const MONTHS = 6;

    /** Days a website stays up after its time is over, so a late payment doesn't take it down. */
    public const GRACE_DAYS = 3;

    /** The most websites a paying account can have, and the most a free (team) account can have. */
    public const SITE_LIMIT = 100;
    public const FREE_SITE_LIMIT = 5;

    /** Shown as "ending soon" this many days before the end. */
    public const SOON_DAYS = 14;

    /** What it costs to put one website live, in naira, as set in the admin panel. */
    public static function priceNaira(): int
    {
        $price = (int) AppSettings::get('website_publish_price_naira');

        return $price > 0 ? $price : self::PRICE;
    }

    public static function priceKobo(): int
    {
        return self::priceNaira() * 100;
    }

    /**
     * Is paying to publish switched on? An admin turns it on in Settings. While it is off, everything works as before:
     * websites publish for free, never expire, and everyone can have up to the old limit.
     */
    public static function charging(): bool
    {
        return AppSettings::get('paid_publishing') === 'on';
    }

    /** Team accounts publish without paying. Reads the column safely: a user built in memory may not carry it. */
    public static function isFree(?User $user): bool
    {
        return $user !== null && (bool) ($user->getAttributes()['publishing_free'] ?? false);
    }

    public static function siteLimit(?User $user): int
    {
        return (self::isFree($user) || ! self::charging()) ? self::FREE_SITE_LIMIT : self::SITE_LIMIT;
    }

    /** True when the website's paid time (and grace) has not run out. A free account's websites always qualify. */
    public static function covered(Site $site, ?User $owner): bool
    {
        if (! self::charging() || self::isFree($owner)) {
            return true;
        }

        return $site->paid_until !== null && $site->paid_until->copy()->endOfDay()->addDays(self::GRACE_DAYS)->isFuture();
    }

    /** True when the site was switched off because its time ran out (not by us). */
    public static function isExpired(Site $site): bool
    {
        return $site->suspended_at !== null && $site->suspended_reason === 'expired';
    }

    /**
     * Where a website stands: free, draft, live, ending (soon), grace (overdue, still up), or paused.
     */
    public static function state(Site $site, ?User $owner): string
    {
        if (self::isExpired($site)) {
            return 'paused';
        }
        if (! self::charging() || self::isFree($owner)) {
            return $site->published ? 'live' : 'draft';
        }
        if (! $site->published) {
            return 'draft';
        }
        if ($site->paid_until === null) {
            return 'unpaid';
        }
        if ($site->paid_until->copy()->endOfDay()->isPast()) {
            return 'grace';
        }

        return $site->paid_until->lessThanOrEqualTo(now()->addDays(self::SOON_DAYS)->startOfDay()) ? 'ending' : 'live';
    }
}
