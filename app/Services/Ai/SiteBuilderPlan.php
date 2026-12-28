<?php

namespace App\Services\Ai;

use App\Models\Site;
use App\Models\SiteSection;
use App\Models\SitePage;
use App\Support\SiteLinks;
use App\Support\SiteSectionTypes;
use App\Support\SiteStarter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Turns the AI's two answers into a real draft website. Nothing the AI says is used without being checked here. */
class SiteBuilderPlan
{
    /** What a visitor would take as real (reviews, events, sermons, book prices, meeting times): hidden until the owner adds their own. */
    private const HIDE_SAMPLES = ['reviews', 'events', 'sermons', 'books', 'ministries'];

    /** Pages a company or service website commonly has, used to make up the number the owner asked for. */
    private const MORE_PAGES = [
        ['services', 'Services', ['services', 'cta']],
        ['about', 'About', ['about', 'steps']],
        ['portfolio', 'Portfolio', ['gallery', 'cta']],
        ['process', 'How we work', ['steps', 'faq', 'cta']],
        ['solutions', 'Solutions', ['pricing', 'cta']],
        ['why-us', 'Why us', ['about', 'steps', 'cta']],
        ['industries', 'Industries', ['pricing', 'faq']],
        ['faq', 'FAQ', ['faq', 'cta']],
        ['quote', 'Get a quote', ['booking', 'faq']],
        ['support', 'Support', ['faq', 'contact']],
        ['careers', 'Careers', ['text', 'booking']],
        ['contact', 'Contact', ['contact', 'booking']],
    ];

    /** Added to the instructions the AI gets when it arranges a design that keeps its own pages (all but Orbit and one-page sites). */
    public const KEEP_ADVICE = <<<'TXT'
    - This design keeps every page and section it starts with. Return them all with their "ref", choosing a look for each, and do not leave any out. This comes before the limits on how many sections a page has.
    - Add a section only for something the owner asked for that the design does not have yet.
    TXT;

    /**
     * The design's own pages keep every section they start with, in the design's order. The AI chooses their looks and
     * writes their words. It may add sections of other kinds, and pages of its own.
     *
     * @param  array<string, SiteSection>  $refs  the sections the design started with, by the names the AI was given
     */
    public function keepDesign(array $plan, Site $site, array $refs): array
    {
        $keys = $site->pages()->pluck('key', 'id')->all();
        $own = [];
        foreach ($refs as $ref => $section) {
            if (isset($keys[$section->site_page_id])) {
                $own[$keys[$section->site_page_id]][] = ['ref' => $ref, 'type' => $section->type];
            }
        }

        $asked = [];
        foreach ((array) ($plan['pages'] ?? []) as $row) {
            $slug = is_array($row) ? Str::slug((string) ($row['key'] ?? '')) : '';
            if ($slug !== '' && ! isset($asked[$slug])) {
                $asked[$slug] = $row;
            }
        }

        $pages = [];
        foreach ($own as $key => $sections) {
            $row = $asked[$key] ?? ['key' => $key];
            $looks = [];
            $extra = [];
            foreach ((array) ($row['sections'] ?? []) as $item) {
                if (! is_array($item)) {
                    continue;
                }
                if (isset($refs[$item['ref'] ?? ''])) {
                    $looks[$item['ref']] = (string) ($item['look'] ?? '');
                } elseif (! in_array($item['type'] ?? '', array_column($sections, 'type'), true)) {
                    $extra[] = $item;
                }
            }
            $sections = array_map(fn (array $s) => $s + ['look' => $looks[$s['ref']] ?? ''], $sections);
            // Added parts go in above the closing invitations.
            $end = count($sections);
            while ($end > 0 && in_array($sections[$end - 1]['type'], ['cta', 'signup'], true)) {
                $end--;
            }
            array_splice($sections, $end, 0, $extra);
            $row['sections'] = $sections;
            $pages[] = $row;
            unset($asked[$key]);
        }

        return ['pages' => array_merge($pages, array_values($asked))];
    }

    /** "at least 10 pages" → 10. Zero when the owner gave no number. */
    public function pagesAsked(string $description): int
    {
        if (preg_match('/\b(one|single|1)[\s-]*page\b|\blanding page\b/i', $description) === 1) {
            return 1;
        }
        $words = ['two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12];
        if (! preg_match('/\b(\d{1,2}|'.implode('|', array_keys($words)).')\s*\+?\s*pages?\b/i', $description, $m)) {
            return 0;
        }

        return min(SiteSectionTypes::MAX_PAGES, $words[Str::lower($m[1])] ?? (int) $m[1]);
    }

    /** Adds ordinary pages to the AI's plan until there are as many as wanted, each with something on it. */
    public function pad(array $plan, array $design, int $want, string $kind = 'company'): array
    {
        $pages = array_values(array_filter((array) ($plan['pages'] ?? []), fn ($p) => is_array($p) && ! empty($p['sections'])));
        $have = array_map(fn ($p) => SiteGuide::same((string) ($p['key'] ?? '')), $pages);
        $count = count(array_filter($pages, fn ($p) => SiteGuide::same((string) ($p['key'] ?? '')) === 'home' || SiteGuide::filled($p, $design['types'])));

        // The contact page comes first: a website of more than one page always has one.
        $more = SiteGuide::morePages($kind) ?? self::MORE_PAGES;
        usort($more, fn (array $a, array $b) => ($b[0] === 'contact') <=> ($a[0] === 'contact'));

        foreach ($more as [$key, $title, $types]) {
            if ($count >= $want && ! ($key === 'contact' && $want > 1)) {
                continue;
            }
            $types = array_values(array_intersect($types, $design['types']));
            if ($types === [] || in_array(SiteGuide::same($key), $have, true)) {
                continue;
            }
            $pages[] = ['key' => $key, 'title' => $title, 'sections' => array_map(fn (string $type) => ['type' => $type], $types)];
            $have[] = SiteGuide::same($key);
            $count++;
        }

        return ['pages' => $pages];
    }

    /** The main pages come first in the menu, because a long menu shows only the first few and puts the rest under "More". */
    public function orderMenu(Site $site): void
    {
        $first = ['home', 'services', 'menu', 'shop', 'about', 'portfolio', 'gallery'];
        $pages = $site->pages()->orderBy('position')->get();
        $next = count($first);

        foreach ($pages as $page) {
            $at = array_search($page->key, $first, true);
            // Contact is always last.
            $place = $page->key === 'contact' ? SiteSectionTypes::MAX_PAGES + 20 : ($at === false ? $next++ : $at);
            $page->forceFill(['position' => $place])->save();
        }
    }

    /** Colours, light or dark, the menu and contact details. */
    public function brand(Site $site, array $brief, string $description): void
    {
        $accent = $this->readable((string) ($brief['accent'] ?? ''), $site->mode);
        if ($accent !== null) {
            // Buttons take the same colour, with whichever of white or near-black reads better on it.
            $text = $this->contrast($accent, '#FFFFFF') >= $this->contrast($accent, '#111111') ? '#FFFFFF' : '#111111';
            $site->colors = ['accent' => $accent, 'button' => $accent, 'button_text' => $text];
        }

        $tagline = Str::squish((string) ($brief['tagline'] ?? ''));
        if ($tagline !== '' && ! preg_match('/\d|\[/', $tagline)) {
            $site->tagline = Str::limit($tagline, 80, '');
        }

        $contact = [];
        $typed = Str::lower(Str::squish($description));
        $digits = preg_replace('/\D+/', '', $description);
        foreach (['phone' => 30, 'whatsapp' => 30, 'email' => 160, 'address' => 200, 'hours' => 200] as $key => $max) {
            $value = Str::squish((string) ($brief[$key] ?? ''));
            if ($value === '' || mb_strlen($value) > $max) {
                continue;
            }
            if ($key === 'phone' || $key === 'whatsapp') {
                $number = preg_replace('/\D+/', '', $value);
                $ok = strlen($number) >= 10 && str_contains($digits, substr($number, -10));
            } else {
                $ok = str_contains($typed, Str::lower($value)) && ($key !== 'email' || filter_var($value, FILTER_VALIDATE_EMAIL));
            }
            if ($ok) {
                $contact[$key] = $value;
            }
        }
        if ($contact !== []) {
            $site->contact = $contact;
        }

        if ($site->template_key !== 'orbit' && class_exists(\App\Support\SiteNav::class) && Schema::hasColumn('sites', 'nav')) {
            $nav = \App\Support\SiteNav::clean(['layout' => $brief['menu_layout'] ?? null, 'mobile' => $brief['menu_on_phone'] ?? null]);
            if ($nav !== null) {
                $site->forceFill(['nav' => $nav]);
            }
        }

        $site->save();
    }

    /** The pages and sections now on the site, and what may be used, as text for the AI. @return array{0: string, 1: string, 2: array<string, SiteSection>} */
    public function describe(Site $site, array $design, string $kind = 'company', string $description = ''): array
    {
        $refs = [];
        $lines = [];
        foreach ($site->pages()->with('sections')->get() as $page) {
            $lines[] = "page {$page->key} (\"{$page->title}\")".($page->is_visible ? '' : ' [hidden]');
            foreach ($page->sections as $section) {
                $ref = 's'.(count($refs) + 1);
                $refs[$ref] = $section;
                $words = Str::limit((string) ($section->content['title'] ?? $section->content['headline'] ?? ''), 40);
                $lines[] = "  {$ref} {$section->type}, look {$section->variant}".($words !== '' ? ": {$words}" : '');
            }
        }

        $have = array_values(array_unique(array_map(fn (SiteSection $s) => $s->type, $refs)));

        return [implode("\n", $lines), SiteGuide::choices($kind, $design, $have, $description), $refs];
    }

    /**
     * Arranges the pages as planned. Pages the plan leaves out are hidden (not deleted), so the owner can bring them back.
     *
     * @param  array<string, SiteSection>  $refs
     * @return list<int>  the pages arranged; none when the plan could not be used
     */
    public function arrange(Site $site, array $plan, array $refs, array $design): array
    {
        $pages = $site->pages()->with('sections')->get()->keyBy('key');
        // Copies are taken from the sections as they were, before anything moves.
        $original = collect($refs)->values();
        $wanted = [];
        foreach ((array) ($plan['pages'] ?? []) as $row) {
            $key = is_array($row) ? Str::slug((string) ($row['key'] ?? '')) : '';
            if ($key !== '' && ! isset($wanted[$key]) && count($wanted) < SiteSectionTypes::MAX_PAGES) {
                $wanted[$key] = $row;
            }
        }
        // A plan without a usable home page is no plan: keep the design as it is.
        if (! isset($wanted['home']) || count((array) ($wanted['home']['sections'] ?? [])) < 3) {
            return [];
        }
        $wanted = ['home' => $wanted['home']] + $wanted;
        $wanted['home']['sections'] = $this->enough((array) $wanted['home']['sections'], $pages['home'] ?? null, $refs, $design, (array) ($site->contact ?? []));

        $used = [];
        $shown = [];
        $placed = [];
        $order = 0;
        foreach ($wanted as $key => $row) {
            $sections = [];
            foreach (array_slice((array) ($row['sections'] ?? []), 0, SiteSectionTypes::MAX_SECTIONS_PER_PAGE) as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $source = $refs[$item['ref'] ?? ''] ?? null;
                $type = $source?->type ?? (string) ($item['type'] ?? '');
                if (! $source && (! SiteGuide::mayAdd($type) || ! in_array($type, $design['types'], true))) {
                    continue;
                }
                $sections[] = [$source, $type, (string) ($item['look'] ?? '')];
            }
            if ($sections === []) {
                continue;
            }

            $title = Str::limit(Str::squish((string) ($row['title'] ?? '')), 20, '');
            $page = $pages[$key] ?? $site->pages()->create(['key' => $key, 'slug' => $key, 'title' => $title ?: Str::headline($key), 'position' => 0]);
            $page->forceFill(['position' => $order++, 'is_visible' => true, 'show_in_menu' => true]
                + ($title !== '' && $key !== 'home' ? ['title' => $title] : []))->save();

            $position = 0;
            $placed[$page->id] = [];
            foreach ($sections as [$source, $type, $look]) {
                $looks = $design['variants'][$type] ?? [];
                $variant = in_array($look, $looks, true) ? $look : ($source?->variant ?? $looks[0] ?? 'default');
                // The top of the home page slides, when this design can.
                if ($key === 'home' && $type === 'hero' && $position === 0) {
                    $variant = array_values(array_intersect(['slider', 'slides', 'reel', 'banner'], $looks))[0] ?? $variant;
                }
                $hidden = in_array($type, self::HIDE_SAMPLES, true);
                $repeat = isset($shown[$type]) || ($source && isset($used[$source->id]));
                $shown[$type] = true;

                // Move the section itself the first time; a second use is a copy.
                if ($source && ! isset($used[$source->id])) {
                    $used[$source->id] = true;
                    $source->forceFill(['site_page_id' => $page->id, 'position' => $position++, 'variant' => $variant, 'link_key' => null]
                        + ($hidden ? ['is_visible' => false] : []))->save();
                    $placed[$page->id][] = $source->id;

                    continue;
                }

                $from = $source ?? $original->first(fn (SiteSection $s) => $s->type === $type);
                // A part the AI added that needs the owner's own records waits for them, even if the design has a sample to copy.
                $hidden = $hidden || (! $source && SiteGuide::hidden($type, (array) ($site->contact ?? [])));
                $placed[$page->id][] = $page->sections()->create([
                    'type' => $type,
                    'variant' => $variant,
                    'position' => $position++,
                    'content' => SiteGuide::content($type, $page->title, $from?->content, $repeat, $this->blanks($design['new'][$type] ?? [])),
                    'settings' => $from?->settings ?? ['animations' => true],
                ] + ($hidden ? ['is_visible' => false] : []))->id;
            }
        }

        // Sections the plan did not place are removed from the pages it kept. Pages it left out are hidden, whole.
        foreach ($site->pages()->with('sections')->get() as $page) {
            if (isset($placed[$page->id])) {
                $page->sections->reject(fn (SiteSection $s) => in_array($s->id, $placed[$page->id], true))->each->delete();
            } else {
                $page->forceFill(['position' => $order++, 'show_in_menu' => false, 'is_visible' => false])->save();
            }
        }

        self::hideBare($site);
        SiteLinks::relink($site);

        return array_keys($placed);
    }

    /**
     * A home page where nearly everything waits for the owner's records gets parts of the design back,
     * so there is something to see on the first day.
     */
    private function enough(array $planned, ?SitePage $home, array $refs, array $design, array $contact): array
    {
        $shows = function (mixed $item) use ($refs, $design, $contact): bool {
            if (! is_array($item)) {
                return false;
            }
            if (isset($refs[$item['ref'] ?? ''])) {
                return ! in_array($refs[$item['ref']]->type, self::HIDE_SAMPLES, true);
            }
            $type = (string) ($item['type'] ?? '');

            return SiteGuide::mayAdd($type) && in_array($type, $design['types'], true) && ! SiteGuide::hidden($type, $contact);
        };

        $have = count(array_filter($planned, $shows));
        if ($have >= 3 || ! $home) {
            return $planned;
        }

        $named = array_column(array_filter($planned, 'is_array'), 'ref');
        $back = [];
        foreach ($refs as $ref => $section) {
            if ($have + count($back) >= 5) {
                break;
            }
            // Not a part that would only show the design's placeholder people or pictures. Its strip of strengths is fine.
            $theirs = $section->type !== 'stats' && SiteGuide::hidden($section->type, ['address' => 'set']);
            if ($section->site_page_id === $home->id && ! in_array($ref, $named, true) && ! $theirs && $shows(['ref' => $ref])) {
                $back[] = ['ref' => $ref];
            }
        }

        // They go above the rest, under the hero, so they are not cut off by the limit on a page.
        return [...array_slice($planned, 0, 1), ...$back, ...array_slice($planned, 1)];
    }

    /** A page that would open with only a heading or a button, waiting for the owner's records, is taken off for now. */
    public static function hideBare(Site $site): bool
    {
        $any = false;
        foreach ($site->pages()->with('sections')->get() as $page) {
            $sections = $page->sections->map(fn (SiteSection $s) => ['type' => $s->type, 'visible' => (bool) ($s->is_visible ?? true)])->all();
            if ($page->is_visible && $sections !== [] && SiteGuide::bare($page->key, $sections)) {
                $page->forceFill(['is_visible' => false, 'show_in_menu' => false])->save();
                $any = true;
            }
        }

        return $any;
    }

    /** Sample words for a new section become [hints], so nothing reads as a real fact about the business. */
    private function blanks(array $content, bool $inRows = false): array
    {
        foreach ($content as $key => $value) {
            if (is_array($value)) {
                $content[$key] = $this->blanks($value, true);
            } elseif (($inRows || in_array($key, ['text', 'intro'], true)) && is_string($value) && $value !== '' && ! str_contains($value, '[') && ! in_array((string) $key, ['icon', 'photo', 'link', 'readUrl', 'pdfUrl', 'buyUrl', 'label', 'group'], true)) {
                $content[$key] = "[{$value}]";
            }
        }

        return $content;
    }

    /** Sample prices are taken off: a company or platform rarely has a price list to fill in. */
    public function clearSamplePrices(Site $site): void
    {
        foreach ($site->sections()->get() as $section) {
            $content = $section->content;
            $changed = false;
            foreach ((array) ($content['items'] ?? []) as $i => $item) {
                if (is_array($item) && is_string($item['price'] ?? null) && str_contains($item['price'], '[')) {
                    $content['items'][$i]['price'] = '';
                    $changed = true;
                }
            }
            if ($changed) {
                $section->content = $content;
                $section->save();
            }
        }
    }

    private function contrast(string $a, string $b): float
    {
        $light = function (string $hex): float {
            [$r, $g, $bl] = array_map(function ($v) {
                $v = hexdec($v) / 255;

                return $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
            }, str_split(substr($hex, 1), 2));

            return 0.2126 * $r + 0.7152 * $g + 0.0722 * $bl;
        };
        [$x, $y] = [$light($a), $light($b)];

        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }

    /** The colour, made darker on a light website or lighter on a dark one until it can be read. */
    private function readable(string $hex, string $mode): ?string
    {
        if (! preg_match('/^#[0-9A-Fa-f]{6}$/', $hex)) {
            return null;
        }
        $rgb = array_map('hexdec', str_split(substr($hex, 1), 2));
        $back = $mode === 'dark' ? 0.012 : 1.0;
        $light = function (array $c): float {
            [$r, $g, $b] = array_map(function ($v) {
                $v /= 255;

                return $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
            }, $c);

            return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
        };
        for ($i = 0; $i < 20; $i++) {
            $l = $light($rgb);
            if ((max($l, $back) + 0.05) / (min($l, $back) + 0.05) >= 4.5) {
                break;
            }
            $rgb = array_map(fn ($v) => (int) round($mode === 'dark' ? $v + (255 - $v) * 0.15 : $v * 0.88), $rgb);
        }

        return sprintf('#%02X%02X%02X', ...$rgb);
    }
}
