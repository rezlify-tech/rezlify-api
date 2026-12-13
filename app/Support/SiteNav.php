<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Cleans what the owner sends for the website's menu into what is stored. Nothing is stored when the owner has not
 * chosen anything, so a site that never touched it keeps a menu made from its pages (and is not flagged as having
 * unpublished changes).
 *
 * An item is a page of the site, a link anywhere (a page, the shop, WhatsApp, a web address) or a button. Pages and
 * links can have a drop-down of pages and links under them; nothing goes deeper than that.
 */
class SiteNav
{
    public const MAX_ITEMS = 10;

    public const MAX_CHILDREN = 8;

    public const MAX_BUTTONS = 2;

    public const LAYOUTS = ['classic', 'centered', 'split', 'floating', 'pill'];

    public const MOBILE = ['strip', 'full', 'drawer', 'dropdown', 'bottom'];

    /** How the bar at the top is painted: its own fill (the default, not stored) or see-through. */
    public const BARS = ['solid', 'clear', 'tint'];

    public const HEIGHTS = ['slim', 'roomy'];

    public const SIZES = ['sm', 'lg'];

    public const CAPS = ['on', 'off'];

    public const EDGES = ['line', 'shadow'];

    /** A colour the owner picked: six hex digits, nothing else, so it can go straight into a style. */
    public const COLOUR = '/^#[0-9a-f]{6}$/i';

    /** The same rule as validLink, in the form the request validator takes. */
    public const LINK_RULE = '~^(rezlify:(shop|chat|whatsapp|call|email)|/[a-z0-9/_-]*|#[A-Za-z0-9_-]+|https?://\S+)$~i';

    /** Where a link may go: a ready-made place, a page or product of the site, a spot on the page, or a web address. */
    public static function validLink(string $link): bool
    {
        if ($link === '' || strlen($link) > 300 || str_starts_with($link, '//')) {
            return false;
        }

        return (bool) preg_match('~^(rezlify:(shop|chat|whatsapp|call|email)|/[a-z0-9/_-]*|#[A-Za-z0-9_-]+|https?://\S+)$~i', $link);
    }

    /**
     * @param  list<string>  $pageKeys  The keys of the site's pages, so an item pointing at a page that is gone is dropped.
     * @return array<string, mixed>|null
     */
    public static function clean(?array $input, array $pageKeys = []): ?array
    {
        if (! $input) {
            return null;
        }

        $out = [];

        if (in_array($input['layout'] ?? null, self::LAYOUTS, true) && $input['layout'] !== 'classic') {
            $out['layout'] = $input['layout'];
        }
        if (in_array($input['mobile'] ?? null, self::MOBILE, true) && $input['mobile'] !== 'strip') {
            $out['mobile'] = $input['mobile'];
        }
        if (in_array($input['bg'] ?? null, self::BARS, true) && $input['bg'] !== 'solid') {
            $out['bg'] = $input['bg'];
        }
        // The look of the bar: each is kept only when it was chosen, so a site that never touched them keeps its design's own.
        if (($out['bg'] ?? null) === 'tint') {
            if (preg_match(self::COLOUR, (string) ($input['tint'] ?? ''))) {
                $out['tint'] = strtolower($input['tint']);
            }
            $strength = (int) ($input['strength'] ?? 0);
            if ($strength >= 10 && $strength < 100) {
                $out['strength'] = $strength;
            }
            if (($input['blur'] ?? false) === true) {
                $out['blur'] = true;
            }
        }
        foreach (['ink', 'btn'] as $key) {
            if (preg_match(self::COLOUR, (string) ($input[$key] ?? ''))) {
                $out[$key] = strtolower($input[$key]);
            }
        }
        foreach (['height' => self::HEIGHTS, 'size' => self::SIZES, 'caps' => self::CAPS, 'edge' => self::EDGES] as $key => $allowed) {
            if (in_array($input[$key] ?? null, $allowed, true)) {
                $out[$key] = $input[$key];
            }
        }
        if (($input['sticky'] ?? false) === true) {
            $out['sticky'] = true;
        }
        if (($input['wide'] ?? false) === true) {
            $out['wide'] = true;
        }

        $used = [];
        $buttons = 0;
        $items = [];
        foreach (array_slice(array_values((array) ($input['items'] ?? [])), 0, self::MAX_ITEMS) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $kind = $row['kind'] ?? null;
            if ($kind === 'button' && $buttons >= self::MAX_BUTTONS) {
                continue;
            }

            $item = self::entry($row, $kind, $pageKeys, $used, true);
            if ($item === null) {
                continue;
            }

            // The picture for the bottom bar on a phone: the key of one of the icons.
            if ($kind !== 'button' && preg_match('/^[a-z0-9-]{1,30}$/', (string) ($row['icon'] ?? ''))) {
                $item['icon'] = $row['icon'];
            }

            if ($kind === 'button') {
                $buttons++;
                $item['style'] = ($row['style'] ?? null) === 'outline' ? 'outline' : 'filled';
            } else {
                $children = [];
                foreach (array_slice(array_values((array) ($row['children'] ?? [])), 0, self::MAX_CHILDREN) as $child) {
                    $entry = is_array($child) ? self::entry($child, $child['kind'] ?? null, $pageKeys, $used, false) : null;
                    if ($entry !== null && ($entry['kind'] === 'page' || isset($entry['link']))) {
                        $children[] = $entry;
                    }
                }
                if ($children !== []) {
                    $item['children'] = $children;
                }
                // A link with nothing to go to only makes sense as the heading of a drop-down.
                if ($item['kind'] === 'link' && ! isset($item['link']) && $children === []) {
                    continue;
                }
            }

            $items[] = $item;
        }

        if ($items !== []) {
            $out['items'] = $items;
        }

        return $out === [] ? null : $out;
    }

    /**
     * One page, link or button. Returns null when it is not usable.
     *
     * @param  array<string, true>  $used
     * @return array<string, string>|null
     */
    private static function entry(array $row, mixed $kind, array $pageKeys, array &$used, bool $top): ?array
    {
        $allowed = $top ? ['page', 'link', 'button'] : ['page', 'link'];
        if (! in_array($kind, $allowed, true)) {
            return null;
        }

        $label = Str::limit(trim((string) ($row['label'] ?? '')), 40, '');
        $item = ['id' => self::id($row['id'] ?? null, $used), 'kind' => $kind];

        if ($kind === 'page') {
            $page = (string) ($row['page'] ?? '');
            if (! in_array($page, $pageKeys, true)) {
                return null;
            }
            $item['page'] = $page;
            if ($label !== '') {
                $item['label'] = $label;
            }

            return $item;
        }

        $link = trim((string) ($row['link'] ?? ''));
        $hasLink = $link !== '' && self::validLink($link);
        if ($label === '' || ($kind === 'button' && ! $hasLink) || ($link !== '' && ! $hasLink)) {
            return null;
        }
        $item['label'] = $label;
        if ($hasLink) {
            $item['link'] = $link;
        }

        return $item;
    }

    /** Keeps a short id the editor made, or makes one. Every id in the menu is different. */
    private static function id(mixed $given, array &$used): string
    {
        $id = substr((string) preg_replace('/[^a-z0-9]/i', '', (string) $given), 0, 12);
        while ($id === '' || isset($used[$id])) {
            $id = Str::lower(Str::random(8));
        }
        $used[$id] = true;

        return $id;
    }
}
