<?php

namespace App\Services\Ai;

use App\Models\Site;
use App\Models\SiteSection;
use App\Support\ImageStore;
use App\Support\SiteLinks;
use App\Support\SiteSectionTypes;
use App\Support\SiteStarter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/** Turns the AI's two answers into a real draft website. Nothing the AI says is used without being checked here. */
class SiteBuilderPlan
{
    /** What a visitor would take as real (reviews, events, sermons): hidden until the owner adds their own. */
    private const HIDE_SAMPLES = ['reviews', 'events', 'sermons'];

    /** Kinds that may be added to a page. Anything holding claims about the business is left out on purpose. */
    private const ADDABLE = ['about', 'services', 'gallery', 'faq', 'contact', 'cta', 'text', 'map', 'steps', 'booking', 'products', 'categories', 'pricing', 'team', 'menu', 'social', 'signup', 'albums'];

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

        if (class_exists(\App\Support\SiteNav::class) && Schema::hasColumn('sites', 'nav')) {
            $nav = \App\Support\SiteNav::clean(['layout' => $brief['menu_layout'] ?? null, 'mobile' => $brief['menu_on_phone'] ?? null]);
            if ($nav !== null) {
                $site->forceFill(['nav' => $nav]);
            }
        }

        $site->save();
    }

    /** The pages and sections now on the site, and what may be used, as text for the AI. @return array{0: string, 1: string, 2: array<string, SiteSection>} */
    public function describe(Site $site, array $design): array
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

        $have = array_unique(array_map(fn (SiteSection $s) => $s->type, $refs));
        $types = array_values(array_unique([...$have, ...array_intersect(self::ADDABLE, $design['types'])]));
        $choices = array_map(fn (string $type) => "- {$type}: ".implode(', ', array_map(
            fn (string $look) => isset($design['labels'][$type][$look]) ? "{$look} ({$design['labels'][$type][$look]})" : $look,
            $design['variants'][$type] ?? ['default'],
        )), $types);

        return [implode("\n", $lines), implode("\n", $choices), $refs];
    }

    /**
     * Arranges the pages as planned. Pages the plan leaves out are hidden (not deleted), so the owner can bring them back.
     *
     * @param  array<string, SiteSection>  $refs
     */
    public function arrange(Site $site, array $plan, array $refs, array $design): void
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
            return;
        }
        $wanted = ['home' => $wanted['home']] + $wanted;

        $used = [];
        $placed = [];
        $order = 0;
        foreach ($wanted as $key => $row) {
            $sections = [];
            foreach (array_slice((array) ($row['sections'] ?? []), 0, 12) as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $source = $refs[$item['ref'] ?? ''] ?? null;
                $type = $source?->type ?? (string) ($item['type'] ?? '');
                if (! $source && (! in_array($type, self::ADDABLE, true) || ! in_array($type, $design['types'], true))) {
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

                // Move the section itself the first time; a second use is a copy.
                if ($source && ! isset($used[$source->id])) {
                    $used[$source->id] = true;
                    $source->forceFill(['site_page_id' => $page->id, 'position' => $position++, 'variant' => $variant, 'link_key' => null]
                        + ($hidden ? ['is_visible' => false] : []))->save();
                    $placed[$page->id][] = $source->id;

                    continue;
                }

                $from = $source ?? $original->first(fn (SiteSection $s) => $s->type === $type);
                $placed[$page->id][] = $page->sections()->create([
                    'type' => $type,
                    'variant' => $variant,
                    'position' => $position++,
                    'content' => $from?->content ?? $this->blanks($design['new'][$type] ?? []),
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

        SiteLinks::relink($site);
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

    /**
     * Stock photos for the opening section, when it has none. The owner is told to put their own.
     * Work galleries and team pictures are never filled: they would pass off someone else's work as theirs.
     */
    public function photos(Site $site, string $search): int
    {
        $key = (string) config('pexels.key');
        $search = Str::limit(preg_replace('/[^\pL\pN ]+/u', ' ', $search), 60, '');
        if ($key === '' || trim($search) === '') {
            return 0;
        }

        $hero = $site->pages()->where('key', 'home')->first()?->sections()->where('type', 'hero')->first();
        if (! $hero) {
            return 0;
        }

        try {
            $found = Http::withHeaders(['Authorization' => $key])->timeout(8)->acceptJson()
                ->get(rtrim((string) config('pexels.base_url'), '/').'/search', ['query' => $search, 'per_page' => 4, 'orientation' => 'portrait']);
            $urls = [];
            foreach (array_slice((array) $found->json('photos', []), 0, 3) as $photo) {
                $source = (string) ($photo['src']['large'] ?? '');
                if (parse_url($source, PHP_URL_HOST) !== 'images.pexels.com') {
                    continue;
                }
                $image = Http::timeout(8)->get($source);
                if (! $image->successful() || strlen($image->body()) > 8 * 1024 * 1024) {
                    continue;
                }
                $tmp = tempnam(sys_get_temp_dir(), 'px');
                file_put_contents($tmp, $image->body());
                try {
                    if (@getimagesize($tmp) !== false) {
                        $saved = ImageStore::store(new UploadedFile($tmp, 'stock.jpg', null, null, true), "sites/{$site->id}/sections");
                        $urls[] = ImageStore::url($saved['path']);
                    }
                } finally {
                    @unlink($tmp);
                }
            }
        } catch (Throwable $e) {
            report($e);

            return 0;
        }

        if ($urls === []) {
            return 0;
        }

        $content = $hero->content;
        if (($content['photo'] ?? '') !== '' || array_filter((array) ($content['photos'] ?? [])) !== []) {
            return 0;
        }
        $content['photo'] = $urls[0];
        $content['photos'] = array_map(fn ($i) => $urls[$i % count($urls)], [0, 1, 2]);
        $hero->forceFill(['content' => $content])->save();

        return count($urls);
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
