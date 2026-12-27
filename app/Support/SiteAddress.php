<?php

namespace App\Support;

use App\Models\Site;
use App\Models\SiteOldName;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/** A website's address, name.rezlify.com: making one from the business name, and keeping old ones forwarding. */
class SiteAddress
{
    /** How many old addresses one website keeps. Older ones become free for others. */
    public const KEPT = 5;

    public const MAX = 30;

    /** Words that do not name a business, so an address does not start with them. */
    private const SKIP = ['the', 'a', 'an', 'my', 'our', 'mr', 'mrs', 'ms', 'miss', 'dr', 'prof', 'chief', 'and', 'of'];

    /** Held by someone else, or kept for Rezlify. A website's own present and old addresses are its own. */
    public static function taken(string $name, ?Site $site = null): bool
    {
        if ($site && $name === $site->name) {
            return false;
        }

        return in_array($name, SiteSectionTypes::RESERVED_NAMES, true)
            || Site::query()->where('name', $name)->when($site, fn ($q) => $q->whereKeyNot($site->id))->exists()
            || SiteOldName::query()->where('name', $name)->when($site, fn ($q) => $q->where('site_id', '!=', $site->id))->exists();
    }

    /** The wanted address if it is free, else the same with the first free number after it: grace2, grace3. */
    public static function free(string $wanted, ?Site $site = null): string
    {
        $wanted = trim(substr($wanted, 0, self::MAX - 4), '-');
        for ($name = $wanted, $n = 2; self::taken($name, $site); $n++) {
            $name = $wanted.$n;
        }

        return $name;
    }

    /**
     * A free address from the first name of the business: "Grace Bakery" is grace. A first name too short to be an
     * address takes the next word with it. Null when the name gives nothing to go on.
     */
    public static function suggest(string $title, ?Site $site = null): ?string
    {
        $plain = preg_replace(["/['’]s\b/u", "/['’`]/u"], '', Str::lower($title));
        $words = preg_split('/[^a-z0-9]+/', Str::lower(Str::ascii((string) $plain)), -1, PREG_SPLIT_NO_EMPTY);
        if ($words === [] || $words === ['my', 'website']) {
            return null;
        }
        $named = array_values(array_diff($words, self::SKIP)) ?: $words;

        $base = array_shift($named);
        while ((strlen($base) < 3 || ctype_digit($base)) && $named !== []) {
            $base .= array_shift($named);
        }

        return strlen($base) < 3 || str_contains($base, 'rezlify') ? null : self::free($base, $site);
    }

    /** Gives a website without an address one from its name. */
    public static function give(Site $site): void
    {
        // Two people with the same first name can ask at once; the second one simply takes the next number.
        for ($try = 0; $try < 3 && ! $site->name; $try++) {
            if (! ($name = self::suggest((string) $site->title, $site))) {
                return;
            }
            try {
                $site->forceFill(['name' => $name])->save();
            } catch (UniqueConstraintViolationException) {
                $site->forceFill(['name' => null]);
            }
        }
    }

    /** After an address changes: a website that has been live keeps the old one, to forward its links. */
    public static function changed(Site $site, ?string $old): void
    {
        if ($site->name) {
            SiteOldName::query()->where('site_id', $site->id)->where('name', $site->name)->delete();
        }
        if (! $old || $old === $site->name || ! ($site->published || $site->published_at)) {
            return;
        }
        SiteOldName::query()->updateOrCreate(['name' => $old], ['site_id' => $site->id]);

        $keep = SiteOldName::query()->where('site_id', $site->id)->orderByDesc('updated_at')->orderByDesc('id')->limit(self::KEPT)->pluck('id');
        SiteOldName::query()->where('site_id', $site->id)->whereNotIn('id', $keep)->delete();
    }
}
