<?php

namespace App\Support;

/**
 * The website designs owners can start from. A design is listed here only when it is finished:
 * built in code on the web side, with starter content in SiteStarter. That keeps the picker honest.
 * To add a design: build it, add its starter pages, then add one entry below.
 */
class SiteTemplates
{
    /** @var array<string, array{name: string, category: string, blurb: string, accent: string, mode: string, sample_title: string, sample_tagline: string}> */
    private const DESIGNS = [
        'hearth' => [
            'name' => 'Hearth',
            'category' => 'Church',
            'blurb' => 'Calm and modern, in light or dark with a soft film grain: a welcome beside two photos, start-here cards, messages to watch or listen to with thumbnails, events, ways to get involved, your pastors, giving and a prayer request form.',
            'accent' => '#8FB3E0',
            'mode' => 'dark',
            'sample_title' => 'Hearth Church',
            'sample_tagline' => 'Come as you are.',
        ],
        'cornerstone' => [
            'name' => 'Cornerstone',
            'category' => 'Church',
            'blurb' => 'Traditional and tidy, in light or dark: a welcome over a photo with Welcome, Latest and Upcoming tabs, sermon cards that pile up as you scroll, beliefs that slide sideways, events beside a big photo, books, photo albums, giving, a prayer request form and an email signup.',
            'accent' => '#3D5A80',
            'mode' => 'light',
            'sample_title' => 'Cornerstone Church',
            'sample_tagline' => 'Built on Christ, open to everyone.',
        ],
        'lumen' => [
            'name' => 'Lumen',
            'category' => 'Church',
            'blurb' => 'Open and friendly, in light or dark: the latest message in one big rounded photo, icon tabs for ways to get involved, events that slide sideways, your pastors, beliefs, sermon books, photo albums, giving, a prayer request form and an email signup.',
            'accent' => '#2F6F8F',
            'mode' => 'light',
            'sample_title' => 'Lumen Church',
            'sample_tagline' => 'Come as you are. Grow together.',
        ],
        'beacon' => [
            'name' => 'Beacon',
            'category' => 'Church',
            'blurb' => 'Bold and welcoming: a dark welcome with a notice card, big sliding mission words, the latest sermon in one large photo card, two by two ministry tiles, events, beliefs, sermon books, photo albums, your pastors, giving, a prayer request form and an email signup.',
            'accent' => '#4B57F0',
            'mode' => 'light',
            'sample_title' => 'Beacon Church',
            'sample_tagline' => 'A house of hope and welcome.',
        ],
        'shelf' => [
            'name' => 'Shelf',
            'category' => 'Authors',
            'blurb' => 'For authors who sell their books: your best book big at the top with Buy now and Read free sample, a trust strip, best sellers with prices and stars, a find-your-next-book block, a bundle offer, reader reviews, your story and a free-chapter email signup. Light or dark.',
            'accent' => '#054F31',
            'mode' => 'light',
            'sample_title' => 'Tunde Bello',
            'sample_tagline' => 'Short books on leadership, hiring and growing a small business.',
        ],
        'orbit' => [
            'name' => 'Orbit',
            'category' => 'Services',
            'blurb' => 'For tech and other companies: photos that take turns behind a big headline, photo cards with large titles, a dark feature card, a sentence that fills in as you scroll, photo stories, a dark contact band and your name in large letters at the foot.',
            'accent' => '#0A7A55',
            'mode' => 'light',
            'sample_title' => 'Radius Works',
            'sample_tagline' => 'The software company you can rely on for your projects.',
        ],
        'studio' => [
            'name' => 'Studio',
            'hidden' => true,
            'category' => 'Services',
            'blurb' => 'For salons, plumbers, tutors and consultants: service list with prices, your team, reviews and a booking form that emails you.',
            'accent' => '#0F766E',
            'mode' => 'light',
            'sample_title' => 'Glow Beauty Studio',
            'sample_tagline' => 'Look good. Feel good. Book in a minute.',
        ],
        'feast' => [
            'name' => 'Feast',
            'category' => 'Food & drink',
            'blurb' => 'For restaurants, bakeries and caterers: a menu with prices, reviews, and a form to reserve a table or place an order.',
            'accent' => '#E0A458',
            'mode' => 'dark',
            'sample_title' => 'Mama Put Kitchen',
            'sample_tagline' => 'Home-cooked Nigerian food, made fresh daily.',
        ],
        'muse' => [
            'name' => 'Muse',
            'category' => 'Beauty & Fashion',
            'blurb' => 'For salons, makeup artists, tailors and designers: a big lookbook gallery, services with prices, and a booking form.',
            'accent' => '#B4436C',
            'mode' => 'light',
            'sample_title' => 'Amara Styles',
            'sample_tagline' => 'Beauty and fashion, made for you.',
        ],
        'volt' => [
            'name' => 'Volt',
            'hidden' => true,
            'category' => 'Services',
            'blurb' => 'Bold and modern, for trades and repairs: a big headline with floating notes, sliding services, three steps, recent work, reviews and a quote form.',
            'accent' => '#CCFF4D',
            'mode' => 'dark',
            'sample_title' => 'Volt Repairs',
            'sample_tagline' => 'Work that just works.',
        ],
        'aura' => [
            'name' => 'Aura',
            'hidden' => true,
            'category' => 'Services',
            'blurb' => 'Glassy and glowing, for trades and repairs: a headline with a pick-your-problem panel that leads to the quote form, service cards, three steps, recent work, reviews and a quote form.',
            'accent' => '#6EE7FF',
            'mode' => 'dark',
            'sample_title' => 'Aura Cooling',
            'sample_tagline' => 'Done right. Done today.',
        ],
        'lens' => [
            'name' => 'Lens',
            'category' => 'Services',
            'blurb' => 'For photographers, in light and dark: an opening seen through a camera or with your own picture, a contact sheet of your work, before and after, sessions and prices, a booking calendar and private client albums.',
            'accent' => '#121615',
            'mode' => 'light',
            'sample_title' => 'Kemi Ade',
            'sample_tagline' => 'Your day happens once.',
        ],
        'dwell' => [
            'name' => 'Haven',
            'category' => 'Services',
            'blurb' => 'For house and estate agents, in light and dark: a search by area and budget, homes that show the full cost to move in, what you pay on day one, viewing times to pick, the areas you cover and a To Let footer.',
            'accent' => '#1F4BD8',
            'mode' => 'light',
            'sample_title' => 'Femi Homes',
            'sample_tagline' => 'See the full cost first.',
        ],
        'home' => [
            'name' => 'Home',
            'category' => 'Store',
            'blurb' => 'A friendly shop for furniture, home goods and more: a headline beside photos, shop by category, products with tabs and a price filter, promo banners, a flash sale with a countdown, reviews and Rezlify chat.',
            'accent' => '#1F5A3A',
            'mode' => 'light',
            'sample_title' => 'Casa Akure',
            'sample_tagline' => 'Everything for your home, delivered.',
        ],
        'tech' => [
            'name' => 'Tech',
            'category' => 'Store',
            'blurb' => 'Bright and sharp, for phones, laptops and gadgets: a dark hero with a big photo, round category pictures, a dark flash sale with a countdown, products with tabs and a price filter, promo banners, brands and Rezlify chat.',
            'accent' => '#1D5FD8',
            'mode' => 'light',
            'sample_title' => 'Gadget Hub',
            'sample_tagline' => 'The latest tech, at fair prices.',
        ],
        'mall' => [
            'name' => 'Mall',
            'category' => 'Store',
            'blurb' => 'Busy and friendly, for shops that sell many kinds of things: a category menu beside a big banner, perks, big category tiles, a flash sale, products with tabs and a price filter, brands and Rezlify chat.',
            'accent' => '#C2410C',
            'mode' => 'light',
            'sample_title' => 'Akure Mall',
            'sample_tagline' => 'Everything you need, in one place.',
        ],
        'fashion' => [
            'name' => 'Fashion',
            'category' => 'Store',
            'blurb' => 'Soft and neutral, for clothes, shoes, bags and beauty: a centered headline over tall photos, a search with category chips, tall category cards, products with tabs and a price filter, and Rezlify chat.',
            'accent' => '#7A5C48',
            'mode' => 'light',
            'sample_title' => 'Zuri Styles',
            'sample_tagline' => 'Style that fits you.',
        ],
        'hush' => [
            'name' => 'Hush',
            'category' => 'Food & drink',
            'blurb' => 'Dark and warm, for restaurants, grills and kitchens that take orders: a dark panel with one big plate, a menu with category chips, a "Choose" sheet for protein, size and extras with a live price, how ordering works, reviews and Rezlify chat.',
            'accent' => '#B94E31',
            'mode' => 'light',
            'sample_title' => 'Kaito Kitchen',
            'sample_tagline' => 'Made fresh. Made your way.',
        ],
        'swift' => [
            'name' => 'Swift',
            'category' => 'Food & drink',
            'blurb' => 'Built for phones, for kitchens that deliver: a compact banner, a menu in rows with category chips that stay in view, a "Choose" sheet for protein, size and extras with a live price, a basket bar at the bottom, open and closed hours, and delivery or pickup at checkout.',
            'accent' => '#1F4D4A',
            'mode' => 'light',
            'sample_title' => 'Kaito Kitchen',
            'sample_tagline' => 'Hot food, at your door.',
        ],
        'bakery' => [
            'name' => 'Bakery',
            'category' => 'Food & drink',
            'blurb' => 'Soft and warm, for bakeries and cake shops: ready-made treats to add in one tap, custom cakes with size, flavour, layers and a message on the cake, a date picker that respects how much notice you need, delivery or pickup, and Rezlify chat.',
            'accent' => '#5B2F45',
            'mode' => 'light',
            'sample_title' => 'Sweet Tolu',
            'sample_tagline' => 'Baked fresh. Made for your day.',
        ],
        'market' => [
            'name' => 'Market',
            'category' => 'Food & drink',
            'blurb' => 'Fresh and plain, for grocers and farm-produce shops: a hero with a delivery promise, aisle tiles, produce sold by the kilogram or by the piece, a delivery time (morning, afternoon or evening) at checkout, delivery or pickup, and Rezlify chat.',
            'accent' => '#2F6B4A',
            'mode' => 'light',
            'sample_title' => 'Green Basket',
            'sample_tagline' => 'From the farm to your kitchen.',
        ],
        'glow' => [
            'name' => 'Glow',
            'category' => 'Beauty & Fashion',
            'blurb' => 'Soft and clean, for skincare, cosmetics and beauty-product shops: a hero with a promise, shop by concern, gentle product pages, delivery or pickup, and Rezlify chat.',
            'accent' => '#7B4B63',
            'mode' => 'light',
            'sample_title' => 'Pure Glow',
            'sample_tagline' => 'Skin that glows, naturally.',
        ],
        'salon' => [
            'name' => 'Salon',
            'category' => 'Beauty & Fashion',
            'blurb' => 'For hair, nails and makeup: a booking bar on the first screen, services with prices and times, your team, your work, and a booking panel where clients choose a day and a time.',
            'accent' => '#3E6B68',
            'mode' => 'light',
            'sample_title' => 'Maison Bella',
            'sample_tagline' => 'Look good. Book in a minute.',
        ],
    ];

    /** What a new website may start from: the finished designs, and a bare one with only a home page. */
    public static function startable(): array
    {
        return [...self::keys(), 'blank'];
    }

    /** The keys of the finished designs. */
    public static function keys(): array
    {
        return array_keys(self::DESIGNS);
    }

    public static function name(string $key): ?string
    {
        return self::DESIGNS[$key]['name'] ?? null;
    }

    /** What kind of website a design is for, e.g. "Store". */
    public static function category(string $key): ?string
    {
        return self::DESIGNS[$key]['category'] ?? null;
    }

    public static function has(string $key): bool
    {
        return isset(self::DESIGNS[$key]);
    }

    /** The designs and the kinds of website they cover, for the picker. */
    public static function catalogue(): array
    {
        $designs = [];
        $retired = [];
        foreach (self::DESIGNS as $key => $design) {
            if ($design['hidden'] ?? false) {
                $retired[] = ['key' => $key, 'name' => $design['name'], 'category' => $design['category']];

                continue;
            }
            $designs[] = ['key' => $key] + array_diff_key($design, ['sample_title' => 1, 'sample_tagline' => 1])
                + ['pages' => array_map(fn ($page) => ['key' => $page['key'], 'title' => $page['title']], SiteStarter::designPages($key))];
        }

        return ['categories' => array_values(array_unique(array_column($designs, 'category'))), 'templates' => $designs, 'retired' => $retired];
    }

    /**
     * A design as a visitor would see it, filled with its starter words, without making a website.
     * Shaped like a published site so the same page code draws it.
     */
    public static function preview(string $key, ?string $mode = null): ?array
    {
        if (! self::has($key)) {
            return null;
        }
        $design = self::DESIGNS[$key];
        $mode ??= $design['mode'];
        $id = 0;

        return [
            'name' => 'preview',
            'template_key' => $key,
            'mode' => $mode,
            'colors' => [],
            'title' => $design['sample_title'],
            'tagline' => $design['sample_tagline'],
            'logo_path' => null,
            'contact' => ['phone' => '0803 000 0000', 'address' => '1 Market Road, Akure'],
            'social' => [],
            'pages' => array_map(fn (array $page) => [
                'key' => $page['key'],
                'slug' => $page['slug'],
                'title' => $page['title'],
                'show_in_menu' => $page['menu'] ?? true,
                'seo_title' => null,
                'seo_description' => null,
                'sections' => array_map(function (array $section) use (&$id) {
                    [$type, $variant, $content, $settings] = $section;

                    return ['id' => ++$id, 'type' => $type, 'variant' => $variant, 'content' => $content, 'settings' => $settings];
                }, $page['sections']),
            ], SiteStarter::designPages($key)),
        ];
    }
}
