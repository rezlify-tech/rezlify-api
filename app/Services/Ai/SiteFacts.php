<?php

namespace App\Services\Ai;

use App\Models\Site;
use App\Models\SitePage;
use App\Models\SiteProduct;
use App\Models\SiteSection;
use App\Support\ImageStore;
use App\Support\SiteLinks;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * What the owner answered before "Build with AI": their number, location, hours, things they sell and photos.
 * Answers go onto the website as they were typed. What was skipped is left off, so nothing is made up.
 */
class SiteFacts
{
    public const MAX_ITEMS = 12;

    public const MAX_PHOTOS = 8;

    /** A time of day, as in "9am", "9:00 AM" or "18:30". */
    private const TIME = '/\b\d{1,2}([:.]\d{2})?\s*([ap]\.?m\b\.?)|\b\d{1,2}:\d{2}\b/iu';

    /** @var list<int> */
    private array $planned = [];

    public static function rules(): array
    {
        return [
            'facts' => ['sometimes', 'nullable', 'array'],
            'facts.whatsapp' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+()\s-]{7,}$/'],
            'facts.address' => ['nullable', 'string', 'max:200'],
            'facts.hours' => ['nullable', 'string', 'max:200'],
            'facts.items' => ['nullable', 'array', 'max:'.self::MAX_ITEMS],
            'facts.items.*.name' => ['nullable', 'string', 'max:80'],
            'facts.items.*.price' => ['nullable', 'integer', 'min:1', 'max:100000000'],
            'facts.photos' => ['nullable', 'integer', 'min:0', 'max:'.self::MAX_PHOTOS],
        ];
    }

    public static function messages(): array
    {
        return [
            'facts.whatsapp.regex' => 'Type the WhatsApp number using digits, like 0803 123 4567.',
            'facts.items.*.price.integer' => 'Type each price in naira, in whole numbers.',
        ];
    }

    /**
     * The answers, tidied. Rows without a name are dropped; each row keeps its place in the form, as "row".
     *
     * @return array{whatsapp: string, address: string, hours: string, items: list<array{row: int, name: string, price: int|null}>, photos: int}
     */
    public static function clean(array $raw): array
    {
        $line = fn (mixed $v) => trim(str_replace(['[', ']'], '', (string) $v));
        $items = [];
        foreach (array_values((array) ($raw['items'] ?? [])) as $row => $item) {
            $name = Str::squish($line($item['name'] ?? ''));
            if ($name !== '') {
                $items[] = ['row' => $row, 'name' => $name, 'price' => empty($item['price']) ? null : (int) $item['price']];
            }
        }
        $hours = implode("\n", array_filter(array_map(fn (string $l) => Str::squish($l), preg_split('/[\r\n;]+/', $line($raw['hours'] ?? '')))));

        return [
            'whatsapp' => Str::squish((string) ($raw['whatsapp'] ?? '')),
            'address' => Str::squish($line($raw['address'] ?? '')),
            'hours' => $hours,
            'items' => $items,
            'photos' => min(self::MAX_PHOTOS, max(0, (int) ($raw['photos'] ?? 0))),
        ];
    }

    /** The description with the answers under it, for the AI to write from. */
    public static function describe(string $description, array $facts): string
    {
        $lines = [];
        if ($facts['whatsapp'] !== '') {
            $lines[] = 'WhatsApp: '.$facts['whatsapp'];
        }
        if ($facts['address'] !== '') {
            $lines[] = 'Location: '.$facts['address'];
        }
        if ($facts['hours'] !== '') {
            $lines[] = 'Opening hours: '.str_replace("\n", '; ', $facts['hours']);
        }
        if ($facts['items'] !== []) {
            $lines[] = 'What we offer: '.implode('; ', array_map(fn (array $i) => $i['name'].($i['price'] ? ' '.self::naira($i['price']) : ''), $facts['items']));
        }

        return $lines === [] ? $description : $description."\n".implode("\n", $lines);
    }

    /** Contact details, saved before the pages are arranged, so that a map is only hidden when there is no address. */
    public function contact(Site $site, array $facts): void
    {
        $contact = (array) ($site->contact ?? []);
        if ($facts['whatsapp'] !== '') {
            $contact['whatsapp'] = $facts['whatsapp'];
            $contact['phone'] = ($contact['phone'] ?? '') !== '' ? $contact['phone'] : $facts['whatsapp'];
        }
        foreach (['address', 'hours'] as $key) {
            if ($facts[$key] !== '') {
                $contact[$key] = $facts[$key];
            }
        }
        $site->contact = $contact;
        $site->save();
    }

    /**
     * Puts the hours and items on the pages, and takes off what would only show the design's made-up ones.
     *
     * @param  array{types: list<string>, variants: array}  $design
     * @param  list<int>  $planned  the pages the website was arranged into; pages left out stay left out
     * @return array{keep: list<int>, products: list<array{row: int, id: int}>}
     */
    public function apply(Site $site, array $facts, string $kind, array $design, string $description, array $planned): array
    {
        $this->planned = $planned;
        $keep = [];
        $this->hours($site->refresh(), $facts, $keep);
        $products = $this->items($site, $facts, $kind, $design, $description, $keep);

        // Somewhere for their photos, when the plan has no gallery of its own.
        if ($facts['photos'] > 1 && $this->sections($site, 'gallery')->isEmpty()) {
            $this->add($site, $design, 'gallery', ['title' => 'Gallery', 'intro' => '', 'photos' => []], false);
        }

        SiteBuilderPlan::hideBare($site);
        SiteLinks::relink($site);

        return ['keep' => array_values(array_unique($keep)), 'products' => $products];
    }

    /**
     * Puts the owner's own photos up: first as the main pictures, then in the gallery, and matches photos of items
     * to their rows. Safe to call again.
     *
     * @param  list<string>  $photos
     * @param  list<array{name: string, url: string}>  $itemPhotos
     * @param  list<int>  $planned
     */
    public function photos(Site $site, array $photos, array $itemPhotos, array $planned): int
    {
        $this->planned = $planned;
        if (! Cache::add("site-own-photos:{$site->id}", true, now()->addHours(2))) {
            return 0;
        }
        $mine = ImageStore::url("sites/{$site->id}/sections/");
        $ours = fn (mixed $url) => is_string($url) && str_starts_with($url, (string) $mine) && ! str_contains($url, '..');
        $photos = array_slice(array_values(array_filter($photos, $ours)), 0, self::MAX_PHOTOS);
        $used = 0;

        foreach ($itemPhotos as $item) {
            if (! $ours($item['url'] ?? null) || ($name = Str::lower(Str::squish((string) ($item['name'] ?? '')))) === '') {
                continue;
            }
            foreach ($this->sections($site, 'menu', 'pricing', 'services') as $section) {
                $content = $section->content;
                $changed = false;
                foreach ((array) ($content['items'] ?? []) as $i => $row) {
                    if (is_array($row) && array_key_exists('photo', $row) && Str::lower((string) ($row['name'] ?? '')) === $name) {
                        $content['items'][$i]['photo'] = $item['url'];
                        $changed = true;
                    }
                }
                if ($changed) {
                    $section->content = $content;
                    $section->save();
                    $used++;
                }
            }
        }
        if ($photos === []) {
            return $used;
        }

        // The main pictures, in page order: the home page's top comes first.
        $key = "site-pictures:{$site->id}";
        $state = Cache::get($key);
        $left = $photos;
        if (is_array($state)) {
            $boxes = [];
            foreach ($state['boxes'] as $box) {
                $main = in_array($box['targets'][0][1] ?? '', ['photo', 'photos'], true);
                if ($left === [] || ! $main) {
                    $boxes[] = $box;

                    continue;
                }
                $mineNow = array_splice($left, 0, max(1, (int) $box['count']));
                foreach ($box['targets'] as [$sectionId, $path]) {
                    if ($section = $site->sections()->where('site_sections.id', $sectionId)->first()) {
                        $content = $section->content;
                        $content[$path] = $path === 'photos' ? $mineNow : $mineNow[0];
                        $section->content = $content;
                        $section->save();
                        $used++;
                    }
                }
            }
            $state['boxes'] = $boxes;
            Cache::put($key, $state, now()->addHour());
        }

        // The gallery shows them all.
        if (count($photos) > 1) {
            foreach ($this->sections($site, 'gallery') as $section) {
                $content = ['photos' => $photos] + $section->content;
                // It was hidden while the words were written, so it may still hold the design's [hints].
                array_walk_recursive($content, function (&$value) {
                    if (is_string($value) && str_contains($value, '[')) {
                        $value = trim((string) preg_replace('/\[[^\]]*\]/u', '', $value));
                    }
                });
                // A gallery drawn row by row (Lens's contact sheet) gets one row for each of their photos.
                $rows = array_filter((array) ($content['items'] ?? []), 'is_array');
                if ($rows && array_key_exists('photo', reset($rows))) {
                    $blank = array_map(fn () => '', reset($rows));
                    $content['items'] = array_map(fn (string $url) => ['photo' => $url] + $blank, $photos);
                }
                $section->content = $content;
                $section->is_visible = true;
                $section->save();
                $this->show($section->page);
                $used++;
            }
            SiteLinks::relink($site);
        }
        $site->touch();

        return $used;
    }

    private function hours(Site $site, array $facts, array &$keep): void
    {
        $rows = [];
        // Without an answer, hours typed in the description still count. A design's own sample times never do.
        $hours = $facts['hours'] !== '' ? $facts['hours'] : trim((string) ($site->contact['hours'] ?? ''));
        foreach ($hours === '' ? [] : explode("\n", $hours) as $line) {
            // "Monday to Saturday, 8am to 6pm" and "Sunday: 9am" become a day and a time.
            $parts = preg_split('/\s*(?::\s+|,\s*|\s[–-]\s)(?=\d)|\s+(?=\d{1,2}([:.]\d{2})?\s*[ap]\.?m)/iu', $line, 2);
            $rows[] = match (true) {
                count($parts) === 2 && $parts[0] !== '' && ! preg_match('/\d/', $parts[0]) => [$parts[0], $parts[1]],
                // Only times, with no days named.
                preg_match('/^\d/', $line) === 1 => ['Open', $line],
                default => [$line, ''],
            };
        }
        foreach ($this->sections($site, 'hours', 'services') as $section) {
            $content = $section->content;
            $items = array_values(array_filter((array) ($content['items'] ?? []), 'is_array'));
            $timetable = $section->type === 'hours' || $this->isTimetable($items);
            if (! $timetable) {
                continue;
            }
            if ($rows === []) {
                $section->is_visible = false;
                $section->save();

                continue;
            }
            $content['items'] = array_map(fn (array $r) => $section->type === 'hours'
                ? ['day' => $r[0], 'time' => $r[1], 'note' => '']
                : ['label' => $r[0], 'value' => $r[1], 'photo' => ''], $rows);
            if (isset($content['intro'])) {
                $content['intro'] = '';
            }
            $section->content = $content;
            $section->is_visible = true;
            $section->save();
            $this->show($section->page);
            $keep[] = $section->id;
        }
    }

    /** Service times, as the church designs draw them: a name beside a time. */
    private function isTimetable(array $items): bool
    {
        return $items !== [] && array_filter($items, fn (array $i) => preg_match(self::TIME, (string) ($i['value'] ?? '')) === 1) !== [];
    }

    /** @return list<array{row: int, id: int}> the products made, so their photos can be sent to them */
    private function items(Site $site, array $facts, string $kind, array $design, string $description, array &$keep): array
    {
        $items = $facts['items'];
        $lists = $this->sections($site, 'menu', 'pricing');

        if ($items === []) {
            // A menu or a price list with nothing from the owner would be made up.
            if (preg_match('/₦|\bnaira\b|\bN\s?\d{3}/iu', $description) === 1) {
                return [];
            }
            foreach ($lists as $section) {
                if ($section->type === 'menu' || in_array($kind, ['shop', 'restaurant', 'beauty'], true)) {
                    $section->is_visible = false;
                    $section->save();
                }
            }

            return [];
        }

        $priced = array_values(array_filter($items, fn (array $i) => $i['price'] !== null));
        $products = [];
        if (in_array($kind, ['shop', 'restaurant'], true) && $this->sections($site, 'products')->count()) {
            $position = (int) $site->products()->max(Site::PRODUCT_SORT);
            foreach ($priced as $item) {
                $slug = $base = Str::slug($item['name']) ?: 'product';
                for ($n = 2; $slug === 'order' || $site->products()->where('slug', $slug)->exists(); $n++) {
                    $slug = $base.'-'.$n;
                }
                $product = new SiteProduct(['name' => $item['name'], 'slug' => $slug, 'price' => $item['price'] * 100, 'position' => ++$position, 'track_stock' => false]);
                $product->user_id = $site->user_id;
                $product->save();
                $site->products()->attach($product->id, ['sort' => $position]);
                $products[] = ['row' => $item['row'], 'id' => $product->id];
            }
        }
        $sold = count($products) === count($items);

        if ($lists->isEmpty() && ! $sold) {
            $services = $this->sections($site, 'services')->reject(fn (SiteSection $s) => $this->isTimetable(array_values(array_filter((array) ($s->content['items'] ?? []), 'is_array'))));
            // A price needs a price list. Without prices, the services part can carry the names.
            if ($priced === [] && $services->isNotEmpty()) {
                $lists = $services;
            } else {
                $added = $this->add($site, $design, 'pricing', ['title' => 'Our prices', 'intro' => '', 'items' => [['name' => '', 'text' => '', 'price' => '']]]);
                $lists = collect($added ? [$added] : []);
            }
        }

        foreach ($lists as $section) {
            $content = $section->content;
            $first = array_values(array_filter((array) ($content['items'] ?? []), 'is_array'))[0] ?? ['name' => '', 'text' => '', 'price' => ''];
            $blank = array_map(fn () => '', $first);
            $content['items'] = array_map(function (array $item) use ($blank, $section) {
                $row = array_merge($blank, ['name' => $item['name']]);
                if ($section->type !== 'services' || array_key_exists('price', $blank)) {
                    $row['price'] = $item['price'] ? self::naira($item['price']) : '';
                }
                // Rows drawn as "label and value", and Orbit's, which head with a title.
                foreach (['label', 'title'] as $key) {
                    if (array_key_exists($key, $blank)) {
                        $row[$key] = $item['name'];
                    }
                }
                if (array_key_exists('value', $blank) && $item['price']) {
                    $row['value'] = self::naira($item['price']);
                }

                return $row;
            }, $items);
            $section->content = $content;
            $section->is_visible = true;
            $section->save();
            $this->show($section->page);
            $keep[] = $section->id;
        }

        return $products;
    }

    /** A new section on the page where it fits best, above the closing button. */
    private function add(Site $site, array $design, string $type, array $content, bool $visible = true): ?SiteSection
    {
        if (! in_array($type, $design['types'], true)) {
            return null;
        }
        $pages = $site->pages()->with('sections')->whereIn('id', $this->planned)->get()->sortBy('position')->values();
        $page = $pages->first(fn (SitePage $p) => $p->key !== 'home' && $p->sections->contains('type', 'services'))
            ?? $pages->firstWhere('key', 'home') ?? $pages->first();
        if (! $page) {
            return null;
        }
        $sections = $page->sections->sortBy('position')->values();
        $at = $sections->count();
        while ($at > 1 && in_array($sections[$at - 1]->type, ['cta', 'signup', 'contact'], true)) {
            $at--;
        }
        foreach ($sections->slice($at) as $after) {
            $after->position = $after->position + 1;
            $after->save();
        }

        return $page->sections()->create([
            'type' => $type,
            'variant' => $design['variants'][$type][0] ?? 'default',
            'position' => $at < $sections->count() ? $sections[$at]->position - 1 : (int) $sections->max('position') + 1,
            'content' => $content,
            'settings' => ['animations' => true],
            'is_visible' => $visible,
        ]);
    }

    /** @return Collection<int, SiteSection> these kinds of section on the pages the website was arranged into */
    private function sections(Site $site, string ...$types): Collection
    {
        return $site->sections()->with('page')->whereIn('site_sections.type', $types)->whereIn('site_sections.site_page_id', $this->planned)->get()->values()->toBase();
    }

    private function show(?SitePage $page): void
    {
        if ($page && ! $page->is_visible) {
            $page->forceFill(['is_visible' => true, 'show_in_menu' => true])->save();
        }
    }

    public static function naira(int $amount): string
    {
        return '₦'.number_format($amount);
    }
}
