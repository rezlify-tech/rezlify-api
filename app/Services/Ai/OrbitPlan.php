<?php

namespace App\Services\Ai;

use App\Models\Site;
use App\Models\SitePage;
use App\Models\SiteSection;
use App\Support\SiteLinks;
use App\Support\SiteSectionTypes;
use Illuminate\Support\Str;

/**
 * "Build with AI" on the Orbit design (companies and tech businesses). The AI still chooses the pages and writes the
 * words; this keeps the result looking like the design: every page opens well, every section has what its look needs,
 * and nothing is left that only the owner can supply, such as screenshots of their app.
 */
class OrbitPlan
{
    public const KEY = 'orbit';

    /** Added to the instructions the AI gets when it arranges the pages. */
    public const ADVICE = <<<'TXT'
    This design is called Orbit: calm and photo-led, for a company or service business.
    - Keep the pages with keys "what-we-do", "how-we-work" and "contact". You may change their titles to suit the business, but not their keys.
    - The home page: hero, then services (look showcase, two items), then 3 to 5 of: about feature, text statement, about rows, cta photo, and last cta centered. Use cta photo once on the whole website.
    - what-we-do may also use services (look titled).
    - Never use logos: the owner has not given any.
    - Every other page starts with about (look intro).
    - contact uses the look card. faq uses the look lift.
    - Never use the about look screens: it is for screenshots the owner has not given.
    - Add gallery, team, pricing, map, reviews or any other kind of record only if the owner asked for it.
    - A business that takes appointments or quotes may use booking.
    TXT;

    /** Pages that make up the number when the owner asks for many. Each is [key, title, sections as type:look]. */
    private const MORE_PAGES = [
        ['about', 'About us', ['about:intro', 'about:rows', 'cta:centered']],
        ['solutions', 'Solutions', ['about:intro', 'services:titled', 'cta:centered']],
        ['who-we-help', 'Who we help', ['about:intro', 'about:rows', 'faq:lift']],
        ['why-us', 'Why us', ['about:intro', 'about:feature', 'cta:centered']],
        ['faq', 'FAQ', ['about:intro', 'faq:lift', 'cta:centered']],
        ['quote', 'Get a quote', ['about:intro', 'booking:default', 'faq:lift']],
        ['support', 'Support', ['about:intro', 'text:lead', 'faq:lift']],
        ['our-values', 'Our values', ['about:intro', 'text:lead', 'cta:centered']],
        ['getting-started', 'Getting started', ['about:intro', 'steps:photos', 'cta:centered']],
    ];

    /** The pages the design is built around. */
    private const CORE = ['home', 'what-we-do', 'how-we-work', 'contact'];

    /** Kinds the AI may add to those pages, when the owner asked for them. */
    private const EXTRAS = [
        'booking', 'gallery', 'pricing', 'team', 'map', 'hours', 'branches', 'video', 'audio', 'projects', 'listings', 'news', 'careers',
        'downloads', 'events', 'timeline', 'beforeafter', 'countdown', 'announcement', 'policy',
    ];

    /** Menu order. Pages not listed keep their order, before the contact page. */
    private const FIRST = ['home', 'what-we-do', 'services', 'solutions', 'how-we-work', 'about'];

    /** Adds pages to the AI's plan until there are as many as the owner asked for. */
    public static function pad(array $plan, int $want): array
    {
        $pages = array_values(array_filter((array) ($plan['pages'] ?? []), fn ($p) => is_array($p) && ! empty($p['sections'])));
        $keys = array_map(fn ($p) => Str::slug((string) ($p['key'] ?? '')), $pages);
        $have = array_map(SiteGuide::same(...), $keys);
        // The three pages the design is built around count, whether or not the AI listed them.
        $want -= count(array_diff(['what-we-do', 'how-we-work', 'contact'], $keys));
        $count = count(array_filter($pages, fn ($p) => in_array(Str::slug((string) ($p['key'] ?? '')), ['home', ...self::CORE], true) || SiteGuide::filled($p)));

        foreach (self::MORE_PAGES as [$key, $title, $sections]) {
            if ($count >= $want) {
                break;
            }
            if (in_array(SiteGuide::same($key), $have, true)) {
                continue;
            }
            $pages[] = ['key' => $key, 'title' => $title, 'sections' => array_map(function (string $pair) {
                [$type, $look] = explode(':', $pair);

                return ['type' => $type, 'look' => $look];
            }, $sections)];
            $have[] = SiteGuide::same($key);
            $count++;
        }

        return ['pages' => $pages];
    }

    /**
     * The design's own pages keep every section they start with, in the design's order. The AI writes the words;
     * it does not trim or reshuffle these pages. It may only add the few kinds an owner asks for.
     *
     * @param  array<string, SiteSection>  $refs  the sections the design started with, by the names the AI was given
     */
    public static function keepDesign(array $plan, Site $site, array $refs): array
    {
        $keys = [];
        foreach ($site->pages()->get() as $page) {
            $keys[$page->id] = $page->key;
        }
        $own = [];
        foreach ($refs as $ref => $section) {
            $key = $keys[$section->site_page_id] ?? '';
            if (in_array($key, self::CORE, true)) {
                $own[$key][] = ['ref' => $ref, 'type' => $section->type];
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
            $extra = array_values(array_filter((array) ($row['sections'] ?? []), fn ($s) => is_array($s)
                && ! isset($refs[$s['ref'] ?? '']) && in_array($s['type'] ?? '', self::EXTRAS, true)));
            // Extras go in above the closing invitations.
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

    /**
     * Run after the AI's plan has been applied (or has failed).
     *
     * @param  list<int>  $before  the sections the design started with
     */
    public static function tune(Site $site, array $before): void
    {
        self::contactPage($site);
        self::keep($site);

        foreach ($site->pages()->with('sections')->get() as $page) {
            foreach ($page->sections as $section) {
                self::settle($section, $page, in_array($section->id, $before, true));
                self::noLogos($section);
            }
        }

        foreach ($site->pages()->with('sections')->get() as $page) {
            if ($page->is_visible) {
                self::open($page);
            }
        }

        self::signup($site);
        self::menu($site);
        SiteLinks::relink($site);
    }

    /** Stock photos keep the shape of the frame they go in: the cards are tall, everything else is wide. */
    public static function shapes(Site $site, array $pictures): array
    {
        if ($site->template_key !== self::KEY) {
            return $pictures;
        }
        $cards = $site->sections()->where('type', 'services')->pluck('site_sections.id')->all();
        foreach ($pictures as $id => $picture) {
            $pictures[$id]['wide'] = ! in_array($picture['targets'][0][0] ?? 0, $cards, true);
        }

        return $pictures;
    }

    /** Gives a section the look this design wants, and everything that look shows. */
    private static function settle(SiteSection $section, SitePage $page, bool $seeded): void
    {
        $type = $section->type;
        $look = match (true) {
            $type === 'about' && $section->variant === 'screens' => 'rows',
            $type === 'about' && $section->variant === 'statement' => 'split',
            $type === 'contact' => 'card',
            $type === 'faq' => 'lift',
            default => $section->variant,
        };

        $start = self::start($type, $look, $page->title);
        $screens = $type === 'about' && $section->variant === 'screens';
        // A section the AI added was copied from another one: it gets words of its own.
        $content = ! $seeded && $start !== [] ? $start : ($section->content ?? []) + $start;
        if (isset($start['items']) && empty($content['items'])) {
            $content['items'] = $start['items'];
        }
        // Words that sat beside a screenshot invite people to get in touch, so their link leads there.
        if ($screens) {
            foreach ((array) ($content['items'] ?? []) as $i => $item) {
                if (is_array($item) && ($item['link'] ?? '') === '') {
                    $content['items'][$i]['link'] = '/contact';
                }
            }
        }

        $section->variant = $look;
        $section->content = $content;
        $section->save();
    }

    /** Whose logos go on a website is the owner's to say: the strip waits, hidden, and the dark band shows none. */
    private static function noLogos(SiteSection $section): void
    {
        if ($section->type === 'logos') {
            $section->is_visible = false;
        } elseif ($section->type === 'cta' && $section->variant === 'photo' && isset($section->content['items'])) {
            $content = $section->content;
            unset($content['items']);
            $section->content = $content;
        } else {
            return;
        }
        $section->save();
    }

    /** Every page but home and contact opens with a heading over a wide photo, and no page has a second one. */
    private static function open(SitePage $page): void
    {
        $sections = $page->sections()->orderBy('position')->get();
        $isIntro = fn (SiteSection $s) => $s->type === 'about' && $s->variant === 'intro';

        if ($page->key === 'home') {
            $hero = $sections->firstWhere('type', 'hero');
            if ($hero && $sections->first()->id !== $hero->id) {
                $sections = collect([$hero])->concat($sections->reject(fn (SiteSection $s) => $s->id === $hero->id));
            }
        } elseif ($page->key !== 'contact' && $sections->isNotEmpty() && ! in_array($sections->first()->type, ['contact', 'hero'], true)) {
            $intro = $sections->first($isIntro) ?? $page->sections()->create([
                'type' => 'about', 'variant' => 'intro', 'position' => 0,
                'content' => self::start('about', 'intro', $page->title), 'settings' => ['animations' => true],
            ]);
            $sections = collect([$intro])->concat($sections->reject(fn (SiteSection $s) => $s->id === $intro->id));
        }

        foreach ($sections->values() as $position => $section) {
            if ($position > 0 && $isIntro($section)) {
                $content = $section->content;
                $section->variant = 'split';
                $section->content = $content + ['text' => (string) ($content['intro'] ?? '')];
            }
            $section->position = $position;
            $section->save();
        }
    }

    /** The button at the top of every page leads here, so the page is always there, with the form on it. */
    private static function contactPage(Site $site): void
    {
        $page = $site->pages()->where('key', 'contact')->first()
            ?? $site->pages()->create(['key' => 'contact', 'slug' => 'contact', 'title' => 'Contact us', 'position' => 99]);
        $page->forceFill(['is_visible' => true, 'show_in_menu' => false])->save();

        if (! $page->sections()->where('type', 'contact')->exists()) {
            $page->sections()->create([
                'type' => 'contact', 'variant' => 'card', 'position' => 0,
                'content' => self::start('contact', 'card', $page->title), 'settings' => ['animations' => true],
            ]);
        }
    }

    /** What the company does and how it works stay on the website, even when the AI's plan left them out. */
    private static function keep(Site $site): void
    {
        foreach ($site->pages()->with('sections')->get() as $page) {
            if (in_array($page->key, ['what-we-do', 'how-we-work'], true) && ! $page->is_visible && $page->sections->count() >= 2) {
                $page->forceFill(['is_visible' => true, 'show_in_menu' => true])->save();
            }
        }
    }

    /** The email signup is drawn in the footer from the home page. */
    private static function signup(Site $site): void
    {
        $home = $site->pages()->where('key', 'home')->first();
        if (! $home || $home->sections()->where('type', 'signup')->exists()) {
            return;
        }
        $home->sections()->create([
            'type' => 'signup', 'variant' => 'footer', 'position' => (int) $home->sections()->max('position') + 1,
            'content' => ['title' => 'Get our news by email', 'buttonLabel' => 'Subscribe', 'thanks' => 'Thank you. You are on the list.'],
            'settings' => ['animations' => true],
        ]);
    }

    private static function menu(Site $site): void
    {
        $pages = $site->pages()->orderBy('position')->get();
        $next = count(self::FIRST);

        foreach ($pages as $page) {
            $at = array_search($page->key, self::FIRST, true);
            $place = $page->key === 'contact' ? SiteSectionTypes::MAX_PAGES + 20 : ($at === false ? $next++ : $at);
            $page->forceFill(['position' => $place])->save();
        }
    }

    /**
     * Starting words for a look. Headings and buttons are real words; the rest are [hints], which are
     * removed if the AI does not write them.
     */
    private static function start(string $type, string $look, string $page): array
    {
        $title = Str::limit($page, 60, '');
        $three = fn (callable $row) => array_map($row, [1, 2, 3]);

        return match ("{$type}:{$look}") {
            'about:intro' => ['title' => $title, 'intro' => '[One or two sentences about what visitors will find on this page]', 'photo' => ''],
            'about:feature' => [
                'title' => 'Why work with us', 'intro' => '[A line under this heading]', 'heading' => '[A short heading about one strength]',
                'text' => '[Two or three sentences about that strength and what it means for the customer]', 'buttonLabel' => 'See what we do', 'photo' => '',
            ],
            'about:split' => ['title' => $title, 'text' => '[Two or three sentences about this part of the business]', 'photo' => ''],
            'about:rows' => ['items' => array_map(fn (int $n) => [
                'title' => "[Heading {$n}: one thing worth knowing]", 'text' => "[Two sentences about thing {$n} and how it helps the customer]",
                'photo' => '', 'label' => 'Find out more', 'link' => '',
            ], [1, 2])],
            'text:lead' => ['text' => '[Two short paragraphs about this part of the business: what you do for people here and how they can start. Write it in plain words, a few sentences each.]'],
            'text:statement' => ['text' => '[One strong sentence about what the business does for the people it serves]'],
            'services:showcase' => ['title' => $title, 'intro' => '[A line about your work]', 'items' => array_map(fn (int $n) => [
                'name' => "[Service or project {$n}]", 'text' => "[A line about service or project {$n}]", 'photo' => '', 'shot' => '', 'link' => '',
            ], [1, 2])],
            'services:titled' => ['title' => $title, 'intro' => '[A line about what you offer]', 'items' => $three(fn (int $n) => [
                'name' => "[Kind of service {$n}]", 'title' => "[Service {$n} in one to three words]", 'text' => "[A line about service {$n}]", 'photo' => '', 'link' => '',
            ])],
            'faq:lift' => ['title' => 'Questions people ask', 'items' => $three(fn (int $n) => ['q' => "[Question {$n} a customer would ask]", 'a' => "[Answer to question {$n}]"])],
            'steps:photos', 'steps:cards', 'steps:list' => ['title' => 'How it works', 'intro' => '[A line about these steps]', 'items' => $three(fn (int $n) => [
                'title' => ['We listen', 'We plan', 'We deliver'][$n - 1], 'text' => "[Two sentences about step {$n}]", 'points' => "[A short point about step {$n}]", 'photo' => '', 'icon' => '',
            ])],
            'cta:centered' => ['title' => 'Have a project in mind?', 'text' => '[A line inviting people to get in touch]', 'buttonLabel' => 'Contact us'],
            'cta:photo' => ['title' => 'Have a project in mind?', 'buttonLabel' => 'Contact us', 'photo' => ''],
            'contact:card' => [
                'title' => 'Get in touch', 'text' => '[A line asking people to tell you what they need]', 'buttonLabel' => 'Send message',
                'thanks' => 'Thank you. We will get back to you soon.', 'photo' => '',
            ],
            default => [],
        };
    }
}
