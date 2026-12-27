<?php

namespace App\Services\Ai;

use Illuminate\Support\Str;

/**
 * What "Build with AI" knows about websites: the parts each kind of website usually has, most useful
 * first, what each part is for, and which parts hold records that only the owner can give.
 */
class SiteGuide
{
    /** Pages a new website gets when the owner gives no number. */
    public const PAGES = 6;

    /** Looks offered to the AI for each kind of section: a different handful every time, so websites differ. */
    private const LOOKS = 6;

    /** What each kind of section is for. A kind that is not listed here is never added by the AI. */
    private const ABOUT = [
        'hero' => 'the opening screen: a headline and the main button',
        'about' => 'who they are and their story',
        'services' => 'what they do, one card for each service',
        'pricing' => 'services with their prices',
        'products' => 'the goods they sell, from their product list',
        'categories' => 'groups of goods to browse',
        'promos' => 'two offer cards',
        'sale' => 'a timed sale',
        'menu' => 'food or drinks with prices',
        'steps' => 'how ordering, booking or working with them goes',
        'stats' => 'short strengths or numbers',
        'faq' => 'questions customers ask, with answers',
        'cta' => 'a closing invitation with a button',
        'text' => 'one short statement',
        'contact' => 'address, phone, map and a message button',
        'map' => 'where they are on a map',
        'booking' => 'a form to book or to ask',
        'hours' => 'opening times',
        'branches' => 'their locations',
        'gallery' => 'their photos',
        'beforeafter' => 'before and after photos of their work',
        'video' => 'videos',
        'audio' => 'recordings to listen to',
        'projects' => 'past work, one page each',
        'listings' => 'things for sale or rent, such as houses or cars',
        'team' => 'the people',
        'reviews' => 'what customers said',
        'logos' => 'brands or clients',
        'timeline' => 'their history, year by year',
        'news' => 'news posts',
        'events' => 'dated events',
        'countdown' => 'counting down to a date',
        'announcement' => 'a notice strip',
        'careers' => 'job openings',
        'downloads' => 'files to download',
        'policy' => 'privacy, refund or school rules',
        'give' => 'how to give or donate',
        'sermons' => 'church messages',
        'ministries' => 'church groups',
        'books' => 'books',
        'albums' => 'photo albums to view',
        'social' => 'links to their social pages',
        'signup' => 'an email sign-up',
    ];

    /** Records only the owner has. A new one waits, turned off, until they add theirs. */
    private const THEIRS = [
        'reviews', 'events', 'sermons', 'books', 'albums', 'audio', 'video', 'downloads', 'listings', 'projects', 'news', 'careers',
        'branches', 'team', 'logos', 'ministries', 'give', 'gallery', 'beforeafter', 'countdown', 'announcement', 'sale', 'timeline',
        'stats', 'hours', 'social', 'policy',
    ];

    /** Parts whose words belong to the page they are on. */
    private const OWN_WORDS = ['about', 'faq', 'steps', 'text', 'cta'];

    /** Parts that only make sense when goods are sold. */
    private const GOODS = ['products', 'categories', 'promos', 'sale'];

    /** The parts each kind of website usually has, most useful first. */
    private const GUIDES = [
        'company' => ['hero', 'about', 'services', 'steps', 'faq', 'cta', 'contact', 'pricing', 'booking', 'text', 'signup', 'stats', 'projects', 'logos', 'reviews', 'team', 'news', 'careers', 'timeline'],
        'shop' => ['hero', 'categories', 'products', 'promos', 'steps', 'about', 'faq', 'contact', 'cta', 'signup', 'sale', 'reviews', 'logos', 'branches', 'gallery', 'policy', 'announcement'],
        'restaurant' => ['hero', 'menu', 'about', 'steps', 'booking', 'contact', 'faq', 'cta', 'gallery', 'hours', 'reviews', 'events', 'branches', 'products'],
        'church' => ['hero', 'about', 'booking', 'faq', 'contact', 'events', 'sermons', 'ministries', 'give', 'gallery', 'team', 'hours', 'announcement', 'audio', 'downloads', 'cta'],
        'service' => ['hero', 'services', 'steps', 'about', 'faq', 'booking', 'contact', 'cta', 'pricing', 'gallery', 'beforeafter', 'reviews', 'team', 'projects'],
        'beauty' => ['hero', 'pricing', 'about', 'booking', 'faq', 'contact', 'cta', 'steps', 'gallery', 'beforeafter', 'team', 'reviews', 'products'],
        'school' => ['hero', 'about', 'services', 'steps', 'faq', 'contact', 'cta', 'booking', 'stats', 'news', 'events', 'careers', 'downloads', 'gallery', 'team', 'countdown', 'announcement', 'timeline', 'policy'],
        'charity' => ['hero', 'about', 'services', 'steps', 'faq', 'contact', 'cta', 'signup', 'give', 'stats', 'projects', 'news', 'events', 'gallery', 'team', 'timeline'],
        'property' => ['hero', 'about', 'services', 'steps', 'faq', 'booking', 'contact', 'cta', 'listings', 'projects', 'reviews', 'team'],
        'portfolio' => ['hero', 'about', 'services', 'booking', 'contact', 'cta', 'faq', 'pricing', 'gallery', 'projects', 'reviews', 'video', 'albums'],
        'hotel' => ['hero', 'about', 'services', 'booking', 'faq', 'contact', 'map', 'cta', 'pricing', 'gallery', 'reviews'],
        'clinic' => ['hero', 'services', 'about', 'steps', 'booking', 'faq', 'contact', 'cta', 'team', 'hours', 'reviews', 'branches'],
    ];

    /** Looks that only suit a church, an author or a shop, so other websites are not offered them. */
    private const CHURCH_LOOKS = ['booking:prayer', 'faq:beliefs', 'hero:message', 'hero:tabs', 'hero:night'];

    private const BOOK_LOOKS = ['hero:stack', 'hero:center', 'hero:author', 'about:book'];

    private const GOODS_LOOKS = ['hero:menu', 'hero:showcase', 'hero:basket', 'hero:deal'];

    /** A look that shows something the owner has not given. */
    private const NEVER_LOOKS = ['about:screens'];

    /** A word in the owner's description that brings in a part its kind of website does not usually have. */
    private const ASKED_FOR = [
        'video' => '/\bvideos?\b/i', 'careers' => '/\b(careers?|vacanc\w+|we are hiring|job openings?)\b/i', 'branches' => '/\bbranch(es)?\b/i',
        'news' => '/\b(news|blog)\b/i', 'projects' => '/\b(projects?|portfolio)\b/i', 'listings' => '/\b(listings?|for rent|for sale|properties)\b/i',
        'downloads' => '/\bdownloads?\b/i', 'audio' => '/\b(audio|podcasts?|songs?)\b/i', 'gallery' => '/\b(gallery|photos|pictures)\b/i',
        'team' => '/\b(our team|staff)\b/i', 'reviews' => '/\b(reviews?|testimonials?)\b/i', 'events' => '/\bevents?\b/i',
        'countdown' => '/\bcount ?down\b/i', 'announcement' => '/\b(announcement|notice)\b/i', 'give' => '/\b(donat\w+|giving|offering)\b/i',
        'pricing' => '/\b(price ?list|pricing|packages?)\b/i', 'booking' => '/\b(book(ing)?|appointments?|reserv\w+)\b/i',
        'beforeafter' => '/\bbefore (and|&) after\b/i', 'policy' => '/\b(privacy|refund|return) policy\b/i', 'timeline' => '/\b(timeline|our history)\b/i',
        'signup' => '/\b(newsletter|sign ?up|subscribe)\b/i',
    ];

    /** Pages that make up the number, for each kind of website: [key, title, kinds of section]. */
    private const MORE_PAGES = [
        'shop' => [['about', 'About', ['about', 'steps', 'cta']], ['how-to-order', 'How to order', ['steps', 'faq', 'cta']], ['faq', 'Questions', ['faq', 'cta']], ['contact', 'Contact', ['contact', 'faq']], ['delivery', 'Delivery', ['steps', 'faq']], ['help', 'Help', ['faq', 'contact']]],
        'restaurant' => [['about', 'Our story', ['about', 'cta']], ['how-to-order', 'How to order', ['steps', 'faq', 'cta']], ['reserve', 'Reserve', ['booking', 'faq']], ['catering', 'Catering', ['services', 'booking']], ['faq', 'Questions', ['faq', 'cta']], ['contact', 'Contact', ['contact', 'booking']]],
        'church' => [['about', 'About us', ['about', 'faq']], ['new-here', 'New here', ['about', 'faq', 'contact']], ['prayer', 'Prayer', ['booking', 'text']], ['faq', 'Questions', ['faq', 'cta']], ['contact', 'Contact', ['contact', 'booking']], ['beliefs', 'Beliefs', ['text', 'faq']]],
        'work' => [['services', 'Services', ['services', 'cta']], ['about', 'About', ['about', 'steps']], ['how-it-works', 'How it works', ['steps', 'faq', 'cta']], ['book', 'Book', ['booking', 'faq']], ['faq', 'Questions', ['faq', 'cta']], ['contact', 'Contact', ['contact', 'booking']]],
        'school' => [['about', 'About', ['about', 'steps']], ['admissions', 'Admissions', ['steps', 'faq', 'booking']], ['programmes', 'Programmes', ['services', 'cta']], ['parents', 'Parents', ['text', 'faq']], ['faq', 'Questions', ['faq', 'cta']], ['contact', 'Contact', ['contact', 'booking']]],
        'charity' => [['about', 'About', ['about', 'steps']], ['our-work', 'Our work', ['services', 'cta']], ['get-involved', 'Get involved', ['steps', 'booking']], ['faq', 'Questions', ['faq', 'cta']], ['contact', 'Contact', ['contact', 'booking']], ['story', 'Our story', ['about', 'text']]],
    ];

    /** The kind of website, from the AI's first answer. */
    public static function kind(array $brief): string
    {
        $type = (string) ($brief['site_type'] ?? '');
        if (isset(self::GUIDES[$type])) {
            return $type;
        }

        return ['shop' => 'shop', 'food' => 'restaurant', 'church' => 'church', 'service' => 'service'][$brief['business_kind'] ?? ''] ?? 'company';
    }

    /** @return list<string> */
    public static function kinds(): array
    {
        return array_keys(self::GUIDES);
    }

    public static function mayAdd(string $type): bool
    {
        return isset(self::ABOUT[$type]);
    }

    /** Whether a part the AI added waits, turned off, for the owner. */
    public static function hidden(string $type, array $contact = []): bool
    {
        return in_array($type, self::THEIRS, true) || ($type === 'map' && empty($contact['address']));
    }

    /**
     * The kinds of section the AI may choose from, as text: those this kind of website has, those the owner
     * named, and those already on the website.
     *
     * @param  array{types: list<string>, variants: array, labels?: array}  $design
     * @param  list<string>  $have
     */
    public static function choices(string $kind, array $design, array $have, string $description): string
    {
        $types = self::GUIDES[$kind] ?? self::GUIDES['company'];
        foreach (self::ASKED_FOR as $type => $words) {
            if (preg_match($words, $description) === 1) {
                $types[] = $type;
            }
        }
        if (! in_array($kind, ['shop', 'restaurant', 'beauty'], true)) {
            $types = array_diff($types, self::GOODS);
        }
        $types = array_values(array_unique([...array_intersect($types, $design['types']), ...$have]));

        $books = preg_match('/\b(author|books?)\b/i', $description) === 1;

        return implode("\n", array_map(function (string $type) use ($design, $kind, $books) {
            // The design's own look always, then a few others picked afresh each time.
            $all = array_values($design['variants'][$type] ?? ['default']);
            $own = array_shift($all) ?? 'default';
            $all = array_values(array_filter($all, fn (string $look) => self::suits("{$type}:{$look}", $kind, $books)));
            shuffle($all);
            $looks = array_map(
                fn (string $look) => isset($design['labels'][$type][$look]) ? "{$look} ({$design['labels'][$type][$look]})" : $look,
                [$own, ...array_slice($all, 0, self::LOOKS - 1)],
            );
            $for = self::ABOUT[$type] ?? '';
            $theirs = in_array($type, self::THEIRS, true) ? ' [needs their own]' : '';

            return "- {$type}".($for !== '' ? ": {$for}" : '').$theirs.'. Looks: '.implode(', ', $looks);
        }, $types));
    }

    private static function suits(string $look, string $kind, bool $books): bool
    {
        return ! in_array($look, self::NEVER_LOOKS, true)
            && ($kind === 'church' || ! in_array($look, self::CHURCH_LOOKS, true))
            && ($books || ! in_array($look, self::BOOK_LOOKS, true))
            && ($kind === 'shop' || ! in_array($look, self::GOODS_LOOKS, true));
    }

    /**
     * The words a section the AI added starts with. A part used a second time gets words of its own to be
     * written, so two pages never read the same.
     *
     * @param  array|null  $from  what the same kind of section already holds on this website
     * @param  array  $new  what the design gives a new one
     */
    public static function content(string $type, string $page, ?array $from, bool $repeat, array $new): array
    {
        $page = trim(mb_substr(str_replace(['[', ']'], '', $page), 0, 40));
        if ($from === null && $new === []) {
            return self::fresh($type, $page);
        }
        $base = $from ?? $new;
        if ($from === null && $type === 'services' && count((array) ($new['items'] ?? [])) < 2) {
            $base = ['items' => self::fresh($type, $page)['items']] + $new;
        }

        return $repeat && in_array($type, self::OWN_WORDS, true) ? self::rephrase($base, $page) : $base;
    }

    /** The same boxes, asking for new words. */
    private static function rephrase(array $content, string $page, int $row = 0): array
    {
        $where = "the {$page} page".($row > 0 ? ", part {$row}" : '');
        foreach ($content as $key => $value) {
            if (is_array($value)) {
                $content[$key] = self::rephrase($value, $page, is_int($key) ? $key + 1 : $row);
            } elseif (is_string($value) && trim($value) !== '') {
                $content[$key] = match (true) {
                    in_array($key, ['title', 'heading', 'headline', 'eyebrow', 'highlight'], true) => "[A short heading for {$where}]",
                    in_array($key, ['text', 'intro'], true) => "[Two or three sentences for {$where}, different from what every other page says]",
                    $key === 'q' => "[A question a customer would ask, for {$where}, not asked anywhere else]",
                    $key === 'a' => "[The answer to the question of {$where}, in one or two plain sentences]",
                    in_array($key, ['before', 'after', 'pull', 'points'], true) => "[A few words for {$where}]",
                    default => $value,
                };
            }
        }

        return $content;
    }

    /** Starting words. What is in [brackets] is for the AI to write, and is taken out if it does not. */
    public static function fresh(string $type, string $page): array
    {
        $page = trim(mb_substr(str_replace(['[', ']'], '', $page), 0, 40));
        $rows = fn (callable $row) => array_map($row, [1, 2, 3]);

        return match ($type) {
            'about' => ['title' => "[A short heading for the {$page} page]", 'text' => "[Two or three sentences for the {$page} page, about what matters to a customer there]", 'photo' => ''],
            'faq' => ['title' => 'Questions', 'items' => $rows(fn (int $n) => ['q' => "[Question {$n} a customer would ask, for the {$page} page]", 'a' => "[The answer to question {$n} on the {$page} page, in one or two plain sentences]"])],
            'steps' => ['title' => 'How it works', 'intro' => '', 'items' => $rows(fn (int $n) => ['title' => "[Step {$n} on the {$page} page]", 'text' => "[What happens in step {$n} on the {$page} page, in one or two sentences]", 'icon' => '', 'photo' => ''])],
            'text' => ['text' => "[One strong sentence about what the business does, for the {$page} page]"],
            'cta' => ['title' => "[A short invitation for the {$page} page]", 'text' => '', 'buttonLabel' => 'Contact us'],
            'services' => ['title' => 'What we do', 'intro' => '', 'items' => $rows(fn (int $n) => ['name' => "[Service {$n}, in a few words]", 'text' => "[A line about service {$n} and how it helps]", 'price' => '', 'photo' => ''])],
            'booking' => ['title' => 'Send us a request', 'intro' => 'Fill this in and we will call you soon.', 'buttonLabel' => 'Send', 'thanks' => 'Thank you! We will call you soon.', 'services' => "[Service 1]\n[Service 2]"],
            'contact' => ['title' => 'Contact us', 'buttonLabel' => 'Get directions', 'note' => ''],
            default => [],
        };
    }

    /**
     * The pages that may be added to reach the number wanted.
     *
     * @return list<array{0: string, 1: string, 2: list<string>}>|null  null: the builder's own list for companies
     */
    public static function morePages(string $kind): ?array
    {
        return match ($kind) {
            'shop', 'restaurant', 'church', 'school', 'charity' => self::MORE_PAGES[$kind],
            'service', 'beauty', 'property', 'portfolio', 'hotel', 'clinic' => self::MORE_PAGES['work'],
            default => null,
        };
    }

    /**
     * Whether a page would open with nothing on it but a heading or a button, because the rest waits for the
     * owner's own records. The home, about and contact pages are never taken off.
     *
     * @param  list<array{type: string, visible: bool}>  $sections
     */
    public static function bare(string $key, array $sections): bool
    {
        if ($key === 'home' || preg_match('/about|story|who|contact/i', $key) === 1) {
            return false;
        }
        $shown = array_filter($sections, fn (array $s) => $s['visible']);
        if ($shown === []) {
            return true;
        }

        return count($shown) < count($sections) && array_diff(array_column($shown, 'type'), ['cta', 'text', 'about', 'signup']) === [];
    }

    /**
     * Whether a planned page counts: it must show something before the owner adds their own records.
     *
     * @param  list<string>|null  $types  the kinds the design can draw, or null for any
     */
    public static function filled(array $page, ?array $types = null): bool
    {
        $sections = [];
        foreach ((array) ($page['sections'] ?? []) as $section) {
            if (! is_array($section)) {
                continue;
            }
            $type = (string) ($section['type'] ?? '');
            if (! empty($section['ref'])) {
                $sections[] = ['type' => 'kept', 'visible' => true];
            } elseif (self::mayAdd($type) && ($types === null || in_array($type, $types, true))) {
                $sections[] = ['type' => $type, 'visible' => ! self::hidden($type, ['address' => 'set'])];
            }
        }

        return $sections !== [] && ! self::bare(Str::slug((string) ($page['key'] ?? '')), $sections);
    }

    /** One name for pages that are the same page: "About us" and "About", "How it works" and "How we work". */
    public static function same(string $key): string
    {
        $key = preg_replace('/^(our|the)-|-us$/', '', Str::slug($key));

        return [
            'questions' => 'faq', 'faqs' => 'faq', 'how-it-works' => 'process', 'how-we-work' => 'process', 'story' => 'about',
            'what-we-do' => 'services', 'booking' => 'book', 'book-now' => 'book', 'reservations' => 'reserve', 'reservation' => 'reserve',
            'get-in-touch' => 'contact',
        ][$key] ?? $key;
    }
}
