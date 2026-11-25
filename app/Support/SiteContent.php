<?php

namespace App\Support;

use App\Enums\ListingStatus;
use App\Models\Shop;
use App\Models\Site;
use Illuminate\Validation\ValidationException;

/**
 * What a business webpage is made of, apart from what comes live from Rezlify
 * (products, services, packages, portfolio, reviews, lawyer details).
 *
 *   type         store (an online shop), business (services and bookings) or portfolio (work first)
 *   theme        color (a calm palette), mode (light/dark), layout (classic/bold/minimal),
 *                grid (the hero's grid background), strip (the moving strip under the hero)
 *   headline     the big line at the top (empty: the business name)
 *   about        a few paragraphs
 *   heroPhotoId  one of the business's own photos
 *   sections     the order of the page and which parts are shown (depends on the type)
 *   featured     store: up to 8 of their products, picked by hand
 *   dealsUnder   store: the "Under ₦X" shelf (naira; null: no shelf)
 *   highlights   up to 4 big numbers ("6+" "years in business")
 *   offerings    up to 9 of their own offer cards (title, description, optional "from ₦" price)
 *   gallery      up to 12 of their business photos
 *   testimonials up to 12: name, role, quote, photo (uploaded), rating, social link
 *   faq          up to 10 questions and answers
 *   cta          the closing band: title, text and which button
 *   contact      WhatsApp, phone, email, opening hours, whether to show the address
 *   socials      Instagram, TikTok, Facebook, X, YouTube, LinkedIn (stored as full links)
 *   seo          the title and description Google and link previews show
 *   collections  store: up to 6 sections of their own (a name, a line of text, up to 12 products
 *                and a style: grid, carousel, banner or spotlight). In the section order as "col:{id}".
 *   brand        the logo (the business photo, an uploaded picture or an icon made in the builder:
 *                letters or an icon on a colour, in a shape), the browser-tab icon, and the name at
 *                the top (their own wording, or hidden beside a logo)
 *   portfolio    a portfolio's look: studio (clean, big type), showcase (dark, work fills the screen)
 *                or editorial (warm paper, serif, personal)
 *   business     a business page's look: professional (clean, trust first), bold (dark, big photos)
 *                or friendly (warm and soft)
 *   store        a store's own settings: look (boutique, mega, minimal), the announcement bar,
 *                up to 5 banners (photo, words, button, where it goes) and policy pages
 *                (shipping, returns, privacy, terms; empty: starter text built from the business)
 * Everything is checked by our team before it goes live.
 */
class SiteContent
{
    public const TYPES = ['store', 'business', 'portfolio'];

    /**
     * Ready-made colours (the page's accent). Keys are what's stored; values are for the website.
     * Owners can also use their own: theme.color is then a colour code like "#F68B1E".
     */
    public const COLORS = [
        'green' => '#0B6B45',
        'ink' => '#1F2933',
        'ocean' => '#1D5C8C',
        'plum' => '#6B3A6E',
        'clay' => '#A65A3A',
        'gold' => '#9A7B1C',
        'teal' => '#1E6E6A',
        'rose' => '#A33E5A',
        'orange' => '#F68B1E',
        'red' => '#C62828',
        'navy' => '#14274E',
        'purple' => '#5B2EA6',
        'pink' => '#D63384',
        'sky' => '#0284C7',
        'coral' => '#E8604C',
        'black' => '#0F0F10',
        'chocolate' => '#5A3825',
        'olive' => '#5C6B2E',
    ];

    /** A colour code of their own. */
    public const CUSTOM_COLOR = '/^#[0-9A-Fa-f]{6}$/';

    /** The colour to draw with: a ready-made one, or their own code. */
    public static function accentFor(?string $color): string
    {
        if ($color !== null && preg_match(self::CUSTOM_COLOR, $color)) {
            return strtoupper($color);
        }

        return self::COLORS[$color ?? 'green'] ?? self::COLORS['green'];
    }

    public const MODES = ['light', 'dark'];

    public const LAYOUTS = ['classic', 'bold', 'minimal'];

    /** Store shelves, filled from the business's live products. */
    public const STORE_SECTIONS = ['categories', 'featured', 'new', 'hot', 'deals', 'buynow', 'popular'];

    /** Every section a page can have; which ones a business gets depends on its type and what it does. */
    public const SECTIONS = [
        ...self::STORE_SECTIONS,
        'about', 'highlights', 'products', 'services', 'packages', 'offerings', 'portfolio', 'gallery', 'lawyer',
        'testimonials', 'reviews', 'faq', 'cta', 'contact',
        // The section library (business websites): how it works, areas served, a request form.
        // (Trust badges belong to the top of the page, under the hero, so they aren't a section.)
        'steps', 'areas', 'request',
    ];

    /**
     * Templates: a full design for a kind of business. null keeps the classic looks.
     *   svc-clean    light and calm (cleaners, gardeners, solar, AC repair, laundry)
     *   svc-bold     dark navy, big type, strong shapes (roofers, builders, mechanics)
     *   svc-booking  a request form over the photo (plumbers, fumigation, movers)
     */
    public const TEMPLATES = ['svc-clean', 'svc-bold', 'svc-booking', 'shop-atelier', 'shop-market', 'shop-fresh'];

    /** The kind of website each template is for: services templates for businesses, shop templates for stores. */
    public static function templateFits(?string $template, string $type): bool
    {
        if ($template === null) {
            return true;
        }

        return str_starts_with($template, 'shop-') ? $type === 'store' : $type === 'business';
    }

    /**
     * Photos the owner placed on a template, by spot: the top of the page (hero, plus hero2 and hero3
     * for designs with three), the about section, and each service (offer0 to offer7). Each is one of
     * their business photos or a photo uploaded for the page, with the point to keep in view.
     */
    public const PHOTO_SLOT = '/^(hero[23]?|about|offer[0-7])$/';

    public const PHOTO_KINDS = ['shop', 'upload', 'stock'];

    /**
     * The words on a template the owner changed by clicking them ("offerings/title" => "What we fix").
     * A key that's missing uses the template's words; null hides that piece of text.
     */
    public const TEXT_KEY = '#^[a-z][a-z0-9-]*(/[a-z0-9-]+){1,3}$#';

    public const MAX_TEXTS = 150;

    /**
     * What shows in the sections filled from the business's profile, in the owner's order:
     * their products, projects, packages, Rezlify reviews and trades. A missing list means
     * "automatic" (the first ones from the profile, newest first); a list means exactly those.
     */
    public const PICK_LIMITS = ['products' => 12, 'portfolio' => 9, 'packages' => 6, 'reviews' => 9, 'services' => 5];

    /** The designs each section can be drawn in (null: the template's choice). */
    public const SECTION_DESIGNS = [
        'top' => ['centered', 'split', 'overlap', 'photo'],
        'offerings' => ['cards', 'tiles', 'rows', 'tiers'],
        'steps' => ['cards', 'line'],
        'about' => ['split', 'founder'],
        'highlights' => ['band', 'plain'],
        'gallery' => ['grid', 'mosaic'],
        'testimonials' => ['cards', 'score'],
        'reviews' => ['cards', 'score'],
        'areas' => ['chips', 'cards'],
        'faq' => ['accordion', 'split'],
        'cta' => ['panel', 'band'],
        'request' => ['card', 'split'],
    ];

    /** Sections that start switched off (the owner turns them on). */
    public const OFF_BY_DEFAULT = ['deals'];

    /**
     * "Order by item" on the request form (laundry, tailoring, cleaning…): the owner's price list.
     * Customers count what they want and see an estimate; the business confirms the price.
     * handover: how the job reaches them (we pick up, you drop off, we come to you).
     */
    public const HANDOVERS = ['pickup', 'dropoff', 'home'];

    public const PRICE_LIST_MAX = ['groups' => 6, 'itemsPerGroup' => 30, 'items' => 60];

    public const MAX = ['steps' => 4, 'areas' => 24, 'badges' => 6, 'highlights' => 4, 'offerings' => 9, 'gallery' => 12, 'testimonials' => 12, 'faq' => 10, 'featured' => 8, 'banners' => 5];

    /** A store's own sections: how many, how many products each, and the styles. */
    public const COLLECTION_MAX = 6;

    public const COLLECTION_PRODUCTS = 12;

    public const COLLECTION_STYLES = ['grid', 'carousel', 'banner', 'spotlight'];

    /** "col:a1b2c3d4": a store's own section in the page order. */
    public const COLLECTION_KEY = '/^col:[a-z0-9]{8}$/';

    /** A store's looks: boutique (elegant serif, warm), mega (busy, Jumia-style), minimal (clean, big photos). */
    public const STORE_LOOKS = ['boutique', 'mega', 'minimal'];

    public const POLICIES = ['shipping', 'returns', 'privacy', 'terms'];

    /** A business page's looks: professional (trust first), bold (dark, big photos), friendly (warm, soft). */
    public const BUSINESS_LOOKS = ['professional', 'bold', 'friendly'];

    /** A portfolio's looks: studio (clean, big type), showcase (dark, work first), editorial (warm, serif). */
    public const PORTFOLIO_LOOKS = ['studio', 'showcase', 'editorial'];

    /** Where a banner's button goes. */
    private const BANNER_LINK = '/^(products|buynow|deals|category:[a-z0-9-]{1,120}|product:[0-9A-Za-z]{26})$/';

    public const LOGO_TYPES = ['shop', 'upload', 'mark'];

    public const ICON_TYPES = ['auto', 'upload', 'mark'];

    public const MARK_FONTS = ['sans', 'serif', 'rounded', 'mono'];

    public const MARK_SHAPES = ['square', 'rounded', 'squircle', 'circle'];

    public const MARK_BGS = ['solid', 'gradient', 'none'];

    /*
     * Style: the same choices on every template. "auto" keeps the template's own.
     *   font      a pair of headings + body fonts
     *   corners   sharp, soft or round boxes
     *   buttons   pill, rounded, square or outline
     *   texture   a light pattern behind the page
     *   spacing   room between sections
     */
    public const FONTS = ['auto', 'modern', 'geometric', 'friendly', 'bold', 'tech', 'editorial', 'elegant', 'classic'];

    public const CORNERS = ['auto', 'sharp', 'soft', 'round'];

    public const BUTTONS = ['auto', 'pill', 'rounded', 'square', 'outline'];

    public const TEXTURES = ['auto', 'none', 'grid', 'dots', 'lines', 'grain'];

    public const SPACINGS = ['auto', 'compact', 'regular', 'airy'];

    private const STYLE_DEFAULTS = ['font' => 'auto', 'corners' => 'auto', 'buttons' => 'auto', 'texture' => 'auto', 'spacing' => 'auto'];

    /** The quick action button (WhatsApp by default): the owner can switch it off, rename it, recolour it, or point it elsewhere. */
    public const QUICK_ACTIONS = ['whatsapp', 'call', 'sms', 'instagram', 'telegram', 'email', 'link'];

    private static function quickActionDefaults(?string $phone): array
    {
        return ['on' => $phone !== null, 'action' => 'whatsapp', 'label' => null, 'color' => null, 'value' => null];
    }

    private static function brandDefaults(Shop $shop): array
    {
        return ['logoType' => 'shop', 'logo' => null, 'iconType' => 'auto', 'favicon' => null, 'mark' => self::markDefaults($shop), 'showName' => true, 'name' => null];
    }

    /** A made icon to start from: their initials on the page's colour. */
    private static function markDefaults(Shop $shop): array
    {
        return ['kind' => 'text', 'text' => self::initials((string) $shop->name), 'icon' => 'shopping-bag', 'font' => 'sans', 'bg' => 'solid', 'color' => null, 'color2' => null, 'fg' => null, 'shape' => 'rounded', 'scale' => 62];
    }

    /** "Rez Gadgets Limited" → "RG". */
    private static function initials(string $name): string
    {
        $words = preg_split('/\s+/u', trim((string) preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $name)), -1, PREG_SPLIT_NO_EMPTY);
        $out = implode('', array_map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)), array_slice($words, 0, 2)));

        return $out !== '' ? $out : 'R';
    }

    /** Pages saved before the logo maker: an uploaded logo or tab icon stays in use. */
    private static function normalizeBrand(?array $brand, Shop $shop): array
    {
        $brand ??= [];
        $brand['logoType'] ??= ! empty($brand['logo']) ? 'upload' : 'shop';
        $brand['iconType'] ??= ! empty($brand['favicon']) ? 'upload' : 'auto';
        $brand['mark'] = array_merge(self::markDefaults($shop), $brand['mark'] ?? []);

        return array_merge(self::brandDefaults($shop), $brand);
    }

    private static function storeDefaults(): array
    {
        return [
            'look' => 'minimal',
            'announcement' => null,
            'banners' => [],
            'policies' => array_fill_keys(self::POLICIES, null),
        ];
    }

    public const CTA_BUTTONS = ['whatsapp', 'book', 'shop', 'call'];

    /** Social links: the sites allowed for each, and how a bare handle becomes a link. */
    public const SOCIALS = [
        'instagram' => ['hosts' => ['instagram.com'], 'base' => 'https://instagram.com/'],
        'tiktok' => ['hosts' => ['tiktok.com'], 'base' => 'https://www.tiktok.com/@'],
        'facebook' => ['hosts' => ['facebook.com', 'fb.com'], 'base' => 'https://facebook.com/'],
        'x' => ['hosts' => ['x.com', 'twitter.com'], 'base' => 'https://x.com/'],
        'youtube' => ['hosts' => ['youtube.com', 'youtu.be'], 'base' => 'https://youtube.com/@'],
        'linkedin' => ['hosts' => ['linkedin.com'], 'base' => 'https://www.linkedin.com/in/'],
    ];

    private static function isLawyer(Shop $shop): bool
    {
        return $shop->relationLoaded('lawyer') ? $shop->lawyer !== null : $shop->lawyer()->exists();
    }

    /**
     * The type that fits what the business does: shops get a store; artisans a business page;
     * professionals with a portfolio get a portfolio. The owner can change it.
     */
    public static function autoType(Shop $shop): string
    {
        if (self::isLawyer($shop)) {
            return 'business';
        }
        if (! $shop->offersServices()) {
            return 'store';
        }

        return $shop->kind === Shop::KIND_PROFESSIONAL && $shop->portfolio()->exists() ? 'portfolio' : 'business';
    }

    /** The sections this business can show for a type, in a sensible default order. */
    public static function sectionsFor(Shop $shop, string $type = 'business'): array
    {
        $services = $shop->offersServices();
        $packages = $shop->sellsPackages() ? ['packages'] : [];
        $common = ['gallery', 'testimonials', 'reviews', 'faq', 'cta', 'contact'];

        if (self::isLawyer($shop)) {
            return ['about', 'highlights', 'lawyer', 'offerings', 'gallery', 'testimonials', 'faq', 'cta', 'contact'];
        }

        return match ($type) {
            'store' => [...self::STORE_SECTIONS, 'about', 'highlights', ...($services ? ['services'] : []), ...$common],
            'portfolio' => ['about', 'portfolio', 'highlights', ...($services ? ['services', ...$packages] : []), 'offerings', ...$common],
            default => ['about', 'highlights', ...($services ? ['services', ...$packages] : []), 'offerings', 'steps', 'portfolio', 'products',
                'gallery', 'testimonials', 'reviews', 'areas', 'faq', 'request', 'cta', 'contact'],
        };
    }

    /** The sections a page can have, including a store's own (placed after its shelves). */
    public static function allowedSections(Shop $shop, string $type, array $collections = []): array
    {
        $base = self::sectionsFor($shop, $type);
        if ($type !== 'store' || ! $collections) {
            return $base;
        }
        $own = array_map(fn ($c) => 'col:'.$c['id'], $collections);
        $at = array_search('popular', $base, true);
        $at = $at === false ? 0 : $at + 1;

        return [...array_slice($base, 0, $at), ...$own, ...array_slice($base, $at)];
    }

    /** Default on/off for a list of sections. */
    private static function sectionList(array $keys): array
    {
        return array_map(fn ($k) => ['key' => $k, 'on' => ! in_array($k, self::OFF_BY_DEFAULT, true)], $keys);
    }

    /** A new page, filled in from the business page. */
    public static function defaults(Shop $shop): array
    {
        // Their account's number, if it's a Nigerian one we can use for calls and WhatsApp.
        $digits = preg_replace('/\D/', '', (string) $shop->user?->phone);
        $digits = str_starts_with($digits, '234') && strlen($digits) === 13 ? '0'.substr($digits, 3) : $digits;
        $phone = preg_match('/^0[789][01]\d{8}$/', $digits) ? $digits : null;
        $type = self::autoType($shop);

        return [
            'type' => $type,
            'theme' => ['color' => 'green', 'mode' => 'light', 'layout' => 'classic', 'grid' => true, 'strip' => true, ...self::STYLE_DEFAULTS],
            'quickAction' => self::quickActionDefaults($phone),
            'headline' => null,
            'about' => $shop->description ? mb_substr($shop->description, 0, 1500) : null,
            'heroPhotoId' => $shop->photos()->orderByDesc('is_cover')->orderBy('sort_order')->value('id'),
            'sections' => self::sectionList(self::sectionsFor($shop, $type)),
            'template' => null,
            'heroDesign' => null,
            'images' => [],
            'heroShade' => null,
            'texts' => [],
            'picks' => [],
            'badges' => [],
            'steps' => [],
            'areas' => [],
            'priceList' => null,
            'featured' => [],
            'dealsUnder' => null,
            'collections' => [],
            'highlights' => [],
            'offerings' => [],
            'gallery' => [],
            'testimonials' => [],
            'faq' => [],
            'cta' => null,
            'contact' => ['whatsapp' => $phone, 'phone' => $phone, 'email' => null, 'hours' => null, 'showAddress' => (bool) $shop->address],
            'socials' => array_fill_keys(array_keys(self::SOCIALS), null),
            'seo' => ['title' => null, 'description' => null],
            'brand' => self::brandDefaults($shop),
            'business' => ['look' => 'professional'],
            'portfolio' => ['look' => 'studio'],
            'store' => self::storeDefaults(),
        ];
    }

    /**
     * Pages made before a field existed: fill in the missing parts, and fit the sections to the type
     * (new ones are added near where they belong; empty ones never show on the page).
     */
    public static function normalize(?array $content, Shop $shop): ?array
    {
        if ($content === null) {
            return null;
        }
        // Pages made before there were types keep the layout they had (the owner can switch).
        $content['type'] = in_array($content['type'] ?? null, self::TYPES, true) ? $content['type'] : 'business';
        $content['theme'] = array_merge(['grid' => true, 'strip' => true, ...self::STYLE_DEFAULTS], $content['theme'] ?? []);
        // Pages made before the quick action: on when they have a WhatsApp number.
        $content['quickAction'] = array_merge(self::quickActionDefaults($content['contact']['whatsapp'] ?? null), $content['quickAction'] ?? []);
        $content['template'] = in_array($content['template'] ?? null, self::TEMPLATES, true) && self::templateFits($content['template'], $content['type']) ? $content['template'] : null;
        $content['heroDesign'] = in_array($content['heroDesign'] ?? null, self::SECTION_DESIGNS['top'], true) ? $content['heroDesign'] : null;
        $content['images'] ??= [];
        $content['texts'] ??= [];
        $content['picks'] ??= [];
        $content['heroShade'] ??= null;
        $content['priceList'] ??= null;
        foreach (['highlights', 'offerings', 'gallery', 'testimonials', 'faq', 'featured', 'collections', 'badges', 'steps', 'areas'] as $list) {
            $content[$list] ??= [];
        }
        $content['cta'] ??= null;
        $content['dealsUnder'] ??= null;
        $store = array_merge(self::storeDefaults(), $content['store'] ?? []);
        $store['policies'] = array_merge(array_fill_keys(self::POLICIES, null), $store['policies'] ?? []);
        $content['store'] = $store;
        $content['brand'] = self::normalizeBrand($content['brand'] ?? null, $shop);
        $content['business'] = array_merge(['look' => 'professional'], $content['business'] ?? []);
        $content['portfolio'] = array_merge(['look' => 'studio'], $content['portfolio'] ?? []);
        $content['sections'] = self::fitSections($content['sections'] ?? [], $shop, $content['type'], $content['collections']);

        return $content;
    }

    /** Keeps the owner's order and on/off choices, drops sections the type doesn't have, adds the missing ones. */
    private static function fitSections(array $current, Shop $shop, string $type, array $collections = []): array
    {
        $allowed = self::allowedSections($shop, $type, $collections);
        $have = array_column($current, 'key');
        $sections = array_values(array_filter($current, fn ($s) => in_array($s['key'], $allowed, true)));
        foreach ($allowed as $i => $key) {
            if (! in_array($key, $have, true)) {
                array_splice($sections, min($i, count($sections)), 0, [['key' => $key, 'on' => ! in_array($key, self::OFF_BY_DEFAULT, true)]]);
            }
        }

        return $sections;
    }

    /** Validation rules for saving the draft. */
    public static function rules(): array
    {
        $networks = 'in:'.implode(',', array_keys(self::SOCIALS));

        return [
            'type' => ['sometimes', 'string', 'in:'.implode(',', self::TYPES)],
            'theme' => ['sometimes', 'array'],
            'theme.color' => ['sometimes', 'string', function ($attr, $value, $fail) {
                if (! array_key_exists($value, self::COLORS) && ! preg_match(self::CUSTOM_COLOR, (string) $value)) {
                    $fail('Choose one of the colours, or enter a colour code like #F68B1E.');
                }
            }],
            'theme.mode' => ['sometimes', 'string', 'in:'.implode(',', self::MODES)],
            'theme.layout' => ['sometimes', 'string', 'in:'.implode(',', self::LAYOUTS)],
            'theme.grid' => ['sometimes', 'boolean'],
            'theme.strip' => ['sometimes', 'boolean'],
            'theme.font' => ['sometimes', 'string', 'in:'.implode(',', self::FONTS)],
            'theme.corners' => ['sometimes', 'string', 'in:'.implode(',', self::CORNERS)],
            'theme.buttons' => ['sometimes', 'string', 'in:'.implode(',', self::BUTTONS)],
            'theme.texture' => ['sometimes', 'string', 'in:'.implode(',', self::TEXTURES)],
            'theme.spacing' => ['sometimes', 'string', 'in:'.implode(',', self::SPACINGS)],
            'quickAction' => ['sometimes', 'array'],
            'quickAction.on' => ['sometimes', 'boolean'],
            'quickAction.action' => ['sometimes', 'string', 'in:'.implode(',', self::QUICK_ACTIONS)],
            'quickAction.label' => ['sometimes', 'nullable', 'string', 'max:24'],
            'quickAction.color' => ['sometimes', 'nullable', 'string', 'regex:'.self::CUSTOM_COLOR],
            'quickAction.value' => ['sometimes', 'nullable', 'string', 'max:200'],
            'headline' => ['sometimes', 'nullable', 'string', 'max:80'],
            'about' => ['sometimes', 'nullable', 'string', 'max:1500'],
            'heroPhotoId' => ['sometimes', 'nullable', 'integer'],
            'sections' => ['sometimes', 'array', 'max:'.(count(self::SECTIONS) + self::COLLECTION_MAX)],
            'sections.*.key' => ['required_with:sections', 'string', function ($attr, $value, $fail) {
                if (! in_array($value, self::SECTIONS, true) && ! preg_match(self::COLLECTION_KEY, (string) $value)) {
                    $fail('That section doesn\'t exist.');
                }
            }],

            'collections' => ['sometimes', 'array', 'max:'.self::COLLECTION_MAX],
            'collections.*.id' => ['nullable', 'string', 'regex:/^[a-z0-9]{8}$/'],
            'collections.*.title' => ['required', 'string', 'max:60'],
            'collections.*.text' => ['nullable', 'string', 'max:140'],
            'collections.*.style' => ['required', 'string', 'in:'.implode(',', self::COLLECTION_STYLES)],
            'collections.*.photo' => ['nullable', 'string', 'max:255'],
            'collections.*.button' => ['nullable', 'string', 'max:24'],
            'collections.*.products' => ['present', 'array', 'max:'.self::COLLECTION_PRODUCTS],
            'collections.*.products.*' => ['string', 'size:26'],
            'sections.*.on' => ['required_with:sections', 'boolean'],
            'sections.*.design' => ['sometimes', 'nullable', 'string', 'max:20'],
            'template' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', self::TEMPLATES)],
            'heroDesign' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', self::SECTION_DESIGNS['top'])],
            'badges' => ['sometimes', 'array', 'max:'.self::MAX['badges']],
            'badges.*' => ['nullable', 'string', 'max:40'],
            'steps' => ['sometimes', 'array', 'max:'.self::MAX['steps']],
            'steps.*.title' => ['required', 'string', 'max:40'],
            'steps.*.text' => ['nullable', 'string', 'max:160'],
            'priceList' => ['sometimes', 'nullable', 'array'],
            'priceList.on' => ['sometimes', 'boolean'],
            'priceList.dates' => ['sometimes', 'boolean'],
            'priceList.handover' => ['sometimes', 'array', 'max:'.count(self::HANDOVERS)],
            'priceList.handover.*' => ['string', 'in:'.implode(',', self::HANDOVERS)],
            'priceList.groups' => ['sometimes', 'array', 'max:'.self::PRICE_LIST_MAX['groups']],
            'priceList.groups.*.name' => ['nullable', 'string', 'max:40'],
            'priceList.groups.*.items' => ['present', 'array', 'max:'.self::PRICE_LIST_MAX['itemsPerGroup']],
            'priceList.groups.*.items.*.name' => ['required', 'string', 'max:60'],
            'priceList.groups.*.items.*.price' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'priceList.groups.*.items.*.unit' => ['nullable', 'string', 'max:20'],
            'areas' => ['sometimes', 'array', 'max:'.self::MAX['areas']],
            'areas.*' => ['nullable', 'string', 'max:40'],
            'images' => ['sometimes', 'array', 'max:12'],
            'images.*' => ['nullable', 'array'],
            'images.*.kind' => ['required_with:images.*', 'string', 'in:'.implode(',', self::PHOTO_KINDS)],
            'images.*.ref' => ['required_with:images.*', 'max:255'],
            'images.*.x' => ['sometimes', 'integer', 'between:0,100'],
            'images.*.y' => ['sometimes', 'integer', 'between:0,100'],
            'heroShade' => ['sometimes', 'nullable', 'integer', 'between:0,85'],
            'texts' => ['sometimes', 'array', 'max:'.self::MAX_TEXTS],
            'texts.*' => ['nullable', 'string', 'max:300'],
            'picks' => ['sometimes', 'array'],
            'picks.products' => ['sometimes', 'nullable', 'array', 'max:'.self::PICK_LIMITS['products']],
            'picks.products.*' => ['string', 'size:26'],
            'picks.portfolio' => ['sometimes', 'nullable', 'array', 'max:'.self::PICK_LIMITS['portfolio']],
            'picks.portfolio.*' => ['integer'],
            'picks.packages' => ['sometimes', 'nullable', 'array', 'max:'.self::PICK_LIMITS['packages']],
            'picks.packages.*' => ['integer'],
            'picks.reviews' => ['sometimes', 'nullable', 'array', 'max:'.self::PICK_LIMITS['reviews']],
            'picks.reviews.*' => ['integer'],
            'picks.services' => ['sometimes', 'nullable', 'array', 'max:'.self::PICK_LIMITS['services']],
            'picks.services.*' => ['string', 'max:60'],

            'featured' => ['sometimes', 'array', 'max:'.self::MAX['featured']],
            'featured.*' => ['string', 'size:26'],
            'dealsUnder' => ['sometimes', 'nullable', 'integer', 'min:500', 'max:10000000'],

            'highlights' => ['sometimes', 'array', 'max:'.self::MAX['highlights']],
            'highlights.*.value' => ['required', 'string', 'max:12'],
            'highlights.*.label' => ['required', 'string', 'max:40'],

            'offerings' => ['sometimes', 'array', 'max:'.self::MAX['offerings']],
            'offerings.*.title' => ['required', 'string', 'max:60'],
            'offerings.*.description' => ['nullable', 'string', 'max:240'],
            'offerings.*.price' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'offerings.*.from' => ['sometimes', 'boolean'],

            'gallery' => ['sometimes', 'array', 'max:'.self::MAX['gallery']],
            'gallery.*' => ['integer'],

            'testimonials' => ['sometimes', 'array', 'max:'.self::MAX['testimonials']],
            'testimonials.*.name' => ['required', 'string', 'max:60'],
            'testimonials.*.role' => ['nullable', 'string', 'max:60'],
            'testimonials.*.quote' => ['required', 'string', 'min:10', 'max:400'],
            'testimonials.*.photo' => ['nullable', 'string', 'max:255'],
            'testimonials.*.rating' => ['nullable', 'integer', 'min:1', 'max:5'],
            'testimonials.*.social' => ['nullable', 'array'],
            'testimonials.*.social.network' => ['required_with:testimonials.*.social', 'string', $networks],
            'testimonials.*.social.handle' => ['nullable', 'string', 'max:200'],

            'faq' => ['sometimes', 'array', 'max:'.self::MAX['faq']],
            'faq.*.q' => ['required', 'string', 'max:120'],
            'faq.*.a' => ['required', 'string', 'max:600'],

            'cta' => ['sometimes', 'nullable', 'array'],
            'cta.title' => ['required_with:cta', 'string', 'max:80'],
            'cta.text' => ['nullable', 'string', 'max:160'],
            'cta.button' => ['required_with:cta', 'string', 'in:'.implode(',', self::CTA_BUTTONS)],

            'contact' => ['sometimes', 'array'],
            'contact.whatsapp' => ['nullable', 'string', 'max:20'],
            'contact.phone' => ['nullable', 'string', 'max:20'],
            'contact.email' => ['nullable', 'email', 'max:120'],
            'contact.hours' => ['nullable', 'string', 'max:200'],
            'contact.showAddress' => ['sometimes', 'boolean'],
            'socials' => ['sometimes', 'array'],
            ...collect(self::SOCIALS)->keys()->mapWithKeys(fn ($k) => ["socials.{$k}" => ['nullable', 'string', 'max:200']])->all(),
            'seo' => ['sometimes', 'array'],
            'seo.title' => ['nullable', 'string', 'max:60'],
            'seo.description' => ['nullable', 'string', 'max:160'],

            'business' => ['sometimes', 'array'],
            'business.look' => ['sometimes', 'string', 'in:'.implode(',', self::BUSINESS_LOOKS)],
            'portfolio' => ['sometimes', 'array'],
            'portfolio.look' => ['sometimes', 'string', 'in:'.implode(',', self::PORTFOLIO_LOOKS)],
            'brand' => ['sometimes', 'array'],
            'brand.logo' => ['sometimes', 'nullable', 'string', 'max:255'],
            'brand.favicon' => ['sometimes', 'nullable', 'string', 'max:255'],
            'brand.showName' => ['sometimes', 'boolean'],
            'brand.name' => ['sometimes', 'nullable', 'string', 'max:40'],
            'brand.logoType' => ['sometimes', 'string', 'in:'.implode(',', self::LOGO_TYPES)],
            'brand.iconType' => ['sometimes', 'string', 'in:'.implode(',', self::ICON_TYPES)],
            'brand.mark' => ['sometimes', 'array'],
            'brand.mark.kind' => ['sometimes', 'string', 'in:text,icon'],
            'brand.mark.text' => ['sometimes', 'nullable', 'string', 'regex:/^[\p{L}\p{N}&+]{0,3}$/u'],
            'brand.mark.icon' => ['sometimes', 'string', 'in:'.implode(',', BrandIcons::NAMES)],
            'brand.mark.font' => ['sometimes', 'string', 'in:'.implode(',', self::MARK_FONTS)],
            'brand.mark.bg' => ['sometimes', 'string', 'in:'.implode(',', self::MARK_BGS)],
            'brand.mark.shape' => ['sometimes', 'string', 'in:'.implode(',', self::MARK_SHAPES)],
            'brand.mark.color' => ['sometimes', 'nullable', 'string', 'regex:'.self::CUSTOM_COLOR],
            'brand.mark.color2' => ['sometimes', 'nullable', 'string', 'regex:'.self::CUSTOM_COLOR],
            'brand.mark.fg' => ['sometimes', 'nullable', 'string', 'regex:'.self::CUSTOM_COLOR],
            'brand.mark.scale' => ['sometimes', 'integer', 'between:40,90'],
            'store' => ['sometimes', 'array'],
            'store.look' => ['sometimes', 'string', 'in:'.implode(',', self::STORE_LOOKS)],
            'store.announcement' => ['sometimes', 'nullable', 'array'],
            'store.announcement.text' => ['required_with:store.announcement', 'string', 'max:90'],
            'store.announcement.link' => ['nullable', 'string', 'regex:'.self::BANNER_LINK],
            'store.banners' => ['sometimes', 'array', 'max:'.self::MAX['banners']],
            'store.banners.*.photo' => ['required', 'string', 'max:255'],
            'store.banners.*.title' => ['nullable', 'string', 'max:60'],
            'store.banners.*.text' => ['nullable', 'string', 'max:140'],
            'store.banners.*.button' => ['nullable', 'string', 'max:24'],
            'store.banners.*.link' => ['nullable', 'string', 'regex:'.self::BANNER_LINK],
            'store.policies' => ['sometimes', 'array'],
            ...collect(self::POLICIES)->mapWithKeys(fn ($k) => ["store.policies.{$k}" => ['nullable', 'string', 'max:6000']])->all(),
        ];
    }

    /**
     * Merges the changes into the current draft and tidies them: only this business's sections,
     * photos and products, phone numbers in one format, social handles turned into links.
     */
    public static function merge(array $current, array $input, Shop $shop, ?Site $site = null): array
    {
        $current = self::normalize($current, $shop);
        $next = $current;

        if (isset($input['type']) && $input['type'] !== $current['type']) {
            // A new type: its own sections, keeping the owner's on/off choices for ones they had.
            $next['type'] = $input['type'];
            $next['sections'] = self::fitSections([], $shop, $input['type'], $current['collections']);
            $was = collect($current['sections'])->keyBy('key');
            $next['sections'] = array_map(fn ($s) => $was->has($s['key']) ? ['key' => $s['key'], 'on' => (bool) $was[$s['key']]['on'], ...self::designOf($was[$s['key']])] : $s, $next['sections']);
        }
        if (isset($input['theme'])) {
            $theme = array_intersect_key($input['theme'], array_flip(['color', 'mode', 'layout', 'grid', 'strip', ...array_keys(self::STYLE_DEFAULTS)]));
            if (isset($theme['color']) && preg_match(self::CUSTOM_COLOR, $theme['color'])) {
                $theme['color'] = strtoupper($theme['color']);
            }
            foreach (['grid', 'strip'] as $flag) {
                if (array_key_exists($flag, $theme)) {
                    $theme[$flag] = (bool) $theme[$flag];
                }
            }
            $next['theme'] = array_merge($current['theme'] ?? [], $theme);
        }
        if (array_key_exists('template', $input)) {
            $next['template'] = $input['template'];
        }
        // A template only goes with its own kind of website (switching type drops it).
        if (! self::templateFits($next['template'] ?? null, $next['type'])) {
            $next['template'] = null;
        }
        if (array_key_exists('heroDesign', $input)) {
            $next['heroDesign'] = $input['heroDesign'];
        }
        if (array_key_exists('heroShade', $input)) {
            $next['heroShade'] = $input['heroShade'] === null ? null : (int) $input['heroShade'];
        }
        if (array_key_exists('picks', $input)) {
            $next['picks'] = self::mergePicks($current['picks'] ?? [], $input['picks'], $shop);
        }
        if (array_key_exists('texts', $input)) {
            $texts = [];
            foreach ($input['texts'] as $key => $value) {
                if (! is_string($key) || ! preg_match(self::TEXT_KEY, $key)) {
                    throw ValidationException::withMessages(['texts' => 'Some of the words couldn\'t be saved. Refresh and try again.']);
                }
                $texts[$key] = $value === null ? null : trim((string) $value);
            }
            $next['texts'] = $texts;
        }
        if (array_key_exists('images', $input)) {
            $next['images'] = self::mergeImages($input['images'], $shop, $site);
        }
        foreach (['badges', 'areas'] as $list) {
            if (array_key_exists($list, $input)) {
                // Short labels, no blanks or repeats.
                $next[$list] = array_values(array_unique(array_filter(array_map(fn ($v) => self::text($v), $input[$list]))));
            }
        }
        if (array_key_exists('priceList', $input)) {
            $next['priceList'] = self::mergePriceList($input['priceList']);
        }
        if (array_key_exists('steps', $input)) {
            $next['steps'] = array_values(array_map(fn ($st) => ['title' => trim($st['title']), 'text' => self::text($st['text'] ?? null)], $input['steps']));
        }
        foreach (['headline', 'about'] as $text) {
            if (array_key_exists($text, $input)) {
                $next[$text] = self::text($input[$text]);
            }
        }
        if (array_key_exists('heroPhotoId', $input)) {
            $id = $input['heroPhotoId'];
            if ($id !== null && ! $shop->photos()->whereKey($id)->exists()) {
                throw ValidationException::withMessages(['heroPhotoId' => 'Choose one of your business photos.']);
            }
            $next['heroPhotoId'] = $id;
        }
        if (array_key_exists('collections', $input)) {
            $next['collections'] = self::mergeCollections($input['collections'], $shop, $site);
            // New ones join the page (switched on); deleted ones leave it.
            $next['sections'] = self::fitSections($next['sections'], $shop, $next['type'], $next['collections']);
        }
        if (isset($input['sections'])) {
            $allowed = self::allowedSections($shop, $next['type'], $next['collections']);
            $seen = [];
            $sections = [];
            foreach ($input['sections'] as $s) {
                if (in_array($s['key'], $allowed, true) && ! in_array($s['key'], $seen, true)) {
                    $sections[] = ['key' => $s['key'], 'on' => (bool) $s['on'], ...self::designOf($s)];
                    $seen[] = $s['key'];
                }
            }
            // Anything left out stays at the end, switched off.
            foreach ($allowed as $k) {
                if (! in_array($k, $seen, true)) {
                    $sections[] = ['key' => $k, 'on' => false];
                }
            }
            $next['sections'] = $sections;
        }

        if (array_key_exists('featured', $input)) {
            $ids = array_values(array_unique($input['featured']));
            $mine = $shop->listings()->whereIn('id', $ids)->where('status', ListingStatus::Active)->pluck('id')->all();
            if (count($mine) !== count($ids)) {
                throw ValidationException::withMessages(['featured' => 'Choose from your products that are on sale now.']);
            }
            $next['featured'] = $ids;
        }
        if (array_key_exists('dealsUnder', $input)) {
            $next['dealsUnder'] = $input['dealsUnder'] !== null ? (int) $input['dealsUnder'] : null;
        }

        if (array_key_exists('highlights', $input)) {
            $next['highlights'] = array_values(array_map(fn ($h) => ['value' => trim($h['value']), 'label' => trim($h['label'])], $input['highlights']));
        }
        if (array_key_exists('offerings', $input)) {
            $next['offerings'] = array_values(array_map(fn ($o) => [
                'title' => trim($o['title']),
                'description' => self::text($o['description'] ?? null),
                'price' => isset($o['price']) ? (int) $o['price'] : null,
                'from' => (bool) ($o['from'] ?? false),
            ], $input['offerings']));
        }
        if (array_key_exists('gallery', $input)) {
            $ids = array_values(array_unique(array_map('intval', $input['gallery'])));
            $mine = $shop->photos()->whereIn('id', $ids)->pluck('id')->all();
            if (count($mine) !== count($ids)) {
                throw ValidationException::withMessages(['gallery' => 'Choose from your business photos.']);
            }
            $next['gallery'] = $ids;
        }
        if (array_key_exists('testimonials', $input)) {
            $next['testimonials'] = array_values(array_map(function ($t, $i) use ($site) {
                $photo = $t['photo'] ?? null;
                // Only photos uploaded for this page.
                if ($photo !== null && (! $site || ! str_starts_with($photo, "sites/{$site->id}/"))) {
                    throw ValidationException::withMessages(["testimonials.{$i}.photo" => 'Upload the photo again.']);
                }
                $social = null;
                if (! empty($t['social']['handle'])) {
                    $social = ['network' => $t['social']['network'], 'url' => self::social($t['social']['network'], $t['social']['handle'], "testimonials.{$i}.social.handle")];
                }

                return [
                    'name' => trim($t['name']),
                    'role' => self::text($t['role'] ?? null),
                    'quote' => trim($t['quote']),
                    'photo' => $photo,
                    'rating' => isset($t['rating']) ? (int) $t['rating'] : null,
                    'social' => $social,
                ];
            }, $input['testimonials'], array_keys($input['testimonials'])));
        }
        if (array_key_exists('faq', $input)) {
            $next['faq'] = array_values(array_map(fn ($f) => ['q' => trim($f['q']), 'a' => trim($f['a'])], $input['faq']));
        }
        if (array_key_exists('cta', $input)) {
            $next['cta'] = $input['cta'] ? ['title' => trim($input['cta']['title']), 'text' => self::text($input['cta']['text'] ?? null), 'button' => $input['cta']['button']] : null;
        }

        if (isset($input['contact'])) {
            $c = array_merge($current['contact'] ?? [], $input['contact']);
            // Only check what they changed (a number copied from their account may be in another format).
            foreach (['whatsapp', 'phone'] as $field) {
                if (array_key_exists($field, $input['contact'])) {
                    $c[$field] = self::phone($input['contact'][$field], "contact.{$field}");
                }
            }
            $c['email'] = isset($c['email']) && trim((string) $c['email']) !== '' ? mb_strtolower(trim($c['email'])) : null;
            $c['hours'] = self::text($c['hours'] ?? null);
            $c['showAddress'] = (bool) ($c['showAddress'] ?? false);
            $next['contact'] = array_intersect_key($c, array_flip(['whatsapp', 'phone', 'email', 'hours', 'showAddress']));
        }
        if (isset($input['socials'])) {
            $socials = $current['socials'] ?? [];
            foreach (self::SOCIALS as $key => $_) {
                if (array_key_exists($key, $input['socials'])) {
                    $socials[$key] = self::social($key, $input['socials'][$key], "socials.{$key}");
                }
            }
            $next['socials'] = $socials;
        }
        if (isset($input['quickAction'])) {
            $next['quickAction'] = self::mergeQuickAction($current['quickAction'], $input['quickAction'], $next['contact'] ?? $current['contact']);
        }
        if (isset($input['portfolio']['look'])) {
            $next['portfolio'] = array_merge($current['portfolio'], ['look' => $input['portfolio']['look']]);
        }
        if (isset($input['business']['look'])) {
            $next['business'] = array_merge($current['business'], ['look' => $input['business']['look']]);
        }
        if (isset($input['brand'])) {
            $brand = $current['brand'];
            foreach (['logo', 'favicon'] as $k) {
                if (array_key_exists($k, $input['brand'])) {
                    $path = $input['brand'][$k] ?: null;
                    // Only pictures uploaded for this page.
                    if ($path !== null && (! $site || ! str_starts_with($path, "sites/{$site->id}/"))) {
                        throw ValidationException::withMessages(["brand.{$k}" => 'Upload the picture again.']);
                    }
                    $brand[$k] = $path;
                }
            }
            if (array_key_exists('showName', $input['brand'])) {
                $brand['showName'] = (bool) $input['brand']['showName'];
            }
            if (array_key_exists('name', $input['brand'])) {
                $brand['name'] = self::text($input['brand']['name']);
            }
            if (isset($input['brand']['mark'])) {
                $mark = array_intersect_key($input['brand']['mark'], array_flip(['kind', 'text', 'icon', 'font', 'bg', 'color', 'color2', 'fg', 'shape', 'scale']));
                foreach (['color', 'color2', 'fg'] as $c) {
                    if (array_key_exists($c, $mark)) {
                        $mark[$c] = $mark[$c] ? strtoupper($mark[$c]) : null;
                    }
                }
                if (array_key_exists('text', $mark)) {
                    $mark['text'] = trim((string) $mark['text']) !== '' ? trim((string) $mark['text']) : self::initials((string) $shop->name);
                }
                if (isset($mark['scale'])) {
                    $mark['scale'] = (int) $mark['scale'];
                }
                $brand['mark'] = array_merge($brand['mark'], $mark);
            }
            foreach (['logoType' => 'logo', 'iconType' => 'favicon'] as $type => $picture) {
                if (isset($input['brand'][$type])) {
                    $brand[$type] = $input['brand'][$type];
                }
                // "Your own picture" needs one.
                if ($brand[$type] === 'upload' && empty($brand[$picture])) {
                    throw ValidationException::withMessages(["brand.{$picture}" => $type === 'logoType' ? 'Upload your logo first.' : 'Upload your tab icon first.']);
                }
            }
            $next['brand'] = $brand;
        }
        if (isset($input['store'])) {
            $next['store'] = self::mergeStore($current['store'], $input['store'], $shop, $site);
        }
        if (isset($input['seo'])) {
            $seo = array_merge($current['seo'] ?? [], array_intersect_key($input['seo'], array_flip(['title', 'description'])));
            $next['seo'] = array_map(fn ($v) => self::text($v), $seo);
        }

        return $next;
    }

    /** What the website needs to draw the page (photo IDs and paths become links). */
    public static function present(?array $content, Shop $shop): ?array
    {
        $content = self::normalize($content, $shop);
        if ($content === null) {
            return null;
        }
        $photos = $shop->photos->keyBy('id');
        $stock = $content['template'] ? \App\Models\StockPhoto::forShop($shop) : collect();
        $hero = ! empty($content['heroPhotoId']) ? $photos->get($content['heroPhotoId']) : null;

        return array_merge($content, [
            'theme' => array_merge($content['theme'], ['accent' => self::accentFor($content['theme']['color'] ?? null)]),
            'heroPhotoUrl' => $hero?->url(),
            // Photos placed on the page, with their links (ones since deleted are left out).
            'images' => (object) collect($content['images'])->map(fn ($img) => $img + [
                'url' => match ($img['kind']) {
                    'shop' => $photos->get((int) $img['ref'])?->url(),
                    'stock' => $stock->firstWhere('id', (int) $img['ref'])['url'] ?? \App\Models\StockPhoto::active()->find((int) $img['ref'])?->url(),
                    default => ImageStore::url($img['ref']),
                },
            ])->filter(fn ($img) => $img['url'] !== null)->all(),
            // Chosen products and reviews, ready to show (other picks are in the business profile).
            'picked' => self::resolvePicks($content['picks'] ?? [], $shop),
            // Stock photos for their trade: templates use them until the owner adds their own.
            'stockPhotos' => $content['template'] ? $stock->take(12)->values()->all() : [],
            // Each of their trades' own questions, for the request form (the car, the type of place…).
            'requestForms' => $content['template'] ? (object) collect([$shop->trade, ...($shop->extra_trades ?? [])])
                ->filter(fn ($t) => $t && Trades::find($t))
                ->mapWithKeys(fn ($t) => [$t => \App\Support\BookingForms::for($t)])->all() : (object) [],
            'galleryPhotos' => collect($content['gallery'])->map(fn ($id) => $photos->get($id))->filter()
                ->map(fn ($p) => ['id' => $p->id, 'url' => $p->url(), 'width' => $p->width, 'height' => $p->height])->values()->all(),
            'testimonials' => array_map(fn ($t) => $t + ['photoUrl' => ImageStore::url($t['photo'] ?? null)], $content['testimonials']),
            'collections' => array_map(fn ($c) => $c + ['photoUrl' => ImageStore::url($c['photo'] ?? null)], $content['collections']),
            'brand' => $content['brand'] + [
                'logoUrl' => ImageStore::url($content['brand']['logo']),
                'faviconUrl' => ImageStore::url($content['brand']['favicon']),
            ],
            'store' => array_merge($content['store'], [
                'banners' => array_map(fn ($b) => $b + ['photoUrl' => ImageStore::url($b['photo'])], $content['store']['banners']),
                // What the policy pages show: their own words, or the starter text.
                'policyText' => collect(self::starterPolicies($shop))
                    ->map(fn ($starter, $k) => $content['store']['policies'][$k] ?? $starter)->all(),
            ]),
        ]);
    }

    /** A store's own sections: its own products and uploads only; each gets a lasting id. */
    private static function mergeCollections(array $input, Shop $shop, ?Site $site): array
    {
        $out = [];
        $ids = [];
        foreach (array_values($input) as $i => $c) {
            $id = $c['id'] ?? null;
            while (! $id || in_array($id, $ids, true)) {
                $id = strtolower(\Illuminate\Support\Str::random(8));
                $id = preg_replace('/[^a-z0-9]/', 'x', $id);
            }
            $ids[] = $id;

            $products = array_values(array_unique($c['products'] ?? []));
            if ($products) {
                $mine = $shop->listings()->whereIn('id', $products)->where('status', ListingStatus::Active)->count();
                if ($mine !== count($products)) {
                    throw ValidationException::withMessages(["collections.{$i}.products" => 'Choose from your products that are on sale now.']);
                }
            }
            $photo = $c['photo'] ?? null;
            if ($photo !== null && (! $site || ! str_starts_with($photo, "sites/{$site->id}/"))) {
                throw ValidationException::withMessages(["collections.{$i}.photo" => 'Upload the photo again.']);
            }

            $out[] = [
                'id' => $id,
                'title' => trim($c['title']),
                'text' => self::text($c['text'] ?? null),
                'style' => $c['style'],
                'photo' => $photo,
                'button' => self::text($c['button'] ?? null),
                'products' => $products,
            ];
        }

        return $out;
    }

    /** A store's settings: only this page's own uploads and this business's products and categories. */
    private static function mergeStore(array $current, array $input, Shop $shop, ?Site $site): array
    {
        $next = $current;
        if (isset($input['look'])) {
            $next['look'] = $input['look'];
        }
        if (array_key_exists('announcement', $input)) {
            $a = $input['announcement'];
            $next['announcement'] = $a && trim((string) ($a['text'] ?? '')) !== ''
                ? ['text' => trim($a['text']), 'link' => self::bannerLink($a['link'] ?? null, $shop, 'store.announcement.link')]
                : null;
        }
        if (array_key_exists('banners', $input)) {
            $next['banners'] = array_values(array_map(function ($b, $i) use ($site, $shop) {
                if (! $site || ! str_starts_with((string) $b['photo'], "sites/{$site->id}/")) {
                    throw ValidationException::withMessages(["store.banners.{$i}.photo" => 'Upload the banner photo again.']);
                }

                return [
                    'photo' => $b['photo'],
                    'title' => self::text($b['title'] ?? null),
                    'text' => self::text($b['text'] ?? null),
                    'button' => self::text($b['button'] ?? null),
                    'link' => self::bannerLink($b['link'] ?? null, $shop, "store.banners.{$i}.link"),
                ];
            }, $input['banners'], array_keys($input['banners'])));
        }
        if (isset($input['policies'])) {
            foreach (self::POLICIES as $k) {
                if (array_key_exists($k, $input['policies'])) {
                    $next['policies'][$k] = self::text($input['policies'][$k]);
                }
            }
        }

        return $next;
    }

    /** "product:ID" must be one of their products on sale; "category:slug" a category they sell in. */
    private static function bannerLink(?string $link, Shop $shop, string $field): ?string
    {
        if ($link === null || $link === '') {
            return null;
        }
        if (str_starts_with($link, 'product:')) {
            $ok = $shop->listings()->whereKey(substr($link, 8))->where('status', ListingStatus::Active)->exists();
            if (! $ok) {
                throw ValidationException::withMessages([$field => 'Choose one of your products that is on sale now.']);
            }
        }
        if (str_starts_with($link, 'category:')) {
            $ok = $shop->listings()->where('status', ListingStatus::Active)
                ->whereHas('category', fn ($q) => $q->where('slug', substr($link, 9)))->exists();
            if (! $ok) {
                throw ValidationException::withMessages([$field => 'Choose a category you sell in.']);
            }
        }

        return $link;
    }

    /**
     * Starter policy text for a store that hasn't written its own: honest, built from how Rezlify works.
     *
     * @return array<string, string>
     */
    public static function starterPolicies(Shop $shop): array
    {
        $name = $shop->name;

        return [
            'shipping' => "{$name} delivers or arranges pick-up for every order, as agreed with you at checkout. Choose \"Seller delivers\" or \"Meet in person\" when you pay.\n\nDelivery times and costs depend on where you are. If you need your order by a certain date, add a note at checkout or message us before you pay.\n\nYour payment is held safely by Rezlify until you confirm you've received your order.",
            'returns' => "Check your order when it arrives. If something is wrong, damaged or not as described, don't confirm receipt: report a problem on your order page within the time shown there.\n\nWhile a problem is open, Rezlify holds the money. Our team looks at both sides and can refund you if the item isn't what you paid for.\n\nFor anything else, message {$name} before you confirm receipt.",
            'privacy' => "{$name} uses your name, phone number and delivery details only to process and deliver your order.\n\nPayments are handled by Rezlify. {$name} never sees your card or bank details.\n\nWe don't sell your details. To ask about your data, contact us using the details on this website.",
            'terms' => "By ordering from {$name} you agree to pay the price shown at checkout through Rezlify. Your money is held by Rezlify and only released to {$name} when you confirm you've received your order, or after the time allowed for reporting a problem.\n\nPrices and stock can change without notice. If an item becomes unavailable after you've paid, you'll get a full refund.\n\nRezlify's own terms also apply to every order.",
        ];
    }

    /**
     * The quick action: what it opens and where. An empty value uses their contact details
     * (WhatsApp, phone or email); Instagram, Telegram and links need their own.
     */
    private static function mergeQuickAction(array $current, array $input, array $contact): array
    {
        $qa = array_merge($current, array_intersect_key($input, array_flip(['on', 'action', 'label', 'color', 'value'])));
        $qa['on'] = (bool) $qa['on'];
        $qa['label'] = self::text($qa['label']);
        $qa['color'] = $qa['color'] ? strtoupper($qa['color']) : null;
        $value = self::text($qa['value']);
        $field = 'quickAction.value';

        $qa['value'] = match ($qa['action']) {
            'whatsapp', 'call', 'sms' => self::phone($value, $field),
            'email' => $value === null ? null : (filter_var($value, FILTER_VALIDATE_EMAIL) ? mb_strtolower($value)
                : throw ValidationException::withMessages([$field => 'Enter an email address.'])),
            'instagram' => $value === null ? null : self::social('instagram', $value, $field),
            'telegram' => $value === null ? null : (preg_match('/^@?([A-Za-z0-9_]{5,32})$/', $value, $m) ? $m[1]
                : (preg_match('#^(https?://)?t\.me/([A-Za-z0-9_]{5,32})/?$#i', $value, $m) ? $m[2]
                    : throw ValidationException::withMessages([$field => 'Enter a Telegram username, e.g. @mybusiness.']))),
            'link' => $value === null ? null : (preg_match('#^https://[^\s]+\.[^\s]+$#i', $value) ? $value
                : throw ValidationException::withMessages([$field => 'Enter a full link starting with https://'])),
        };

        // Switched on, it must lead somewhere.
        if ($qa['on'] && $qa['value'] === null) {
            $fallback = match ($qa['action']) {
                'whatsapp' => $contact['whatsapp'] ?? null,
                'call', 'sms' => $contact['phone'] ?? $contact['whatsapp'] ?? null,
                'email' => $contact['email'] ?? null,
                default => null,
            };
            if ($fallback === null) {
                throw ValidationException::withMessages([$field => match ($qa['action']) {
                    'whatsapp' => 'Add your WhatsApp number.',
                    'call', 'sms' => 'Add a phone number.',
                    'email' => 'Add an email address.',
                    'instagram' => 'Add your Instagram username.',
                    'telegram' => 'Add your Telegram username.',
                    default => 'Add the link.',
                }]);
            }
        }

        return $qa;
    }

    /** Chosen products (still on sale) and reviews, in the owner's order. */
    private static function resolvePicks(array $picks, Shop $shop): array
    {
        $out = [];
        if (! empty($picks['products'])) {
            $found = app(\App\Services\Listings\ListingSearch::class)->query(['shop' => $shop->id])
                ->whereIn('listings.id', $picks['products'])->get()->keyBy('id');
            $out['products'] = \App\Http\Resources\ListingSummaryResource::collection(
                collect($picks['products'])->map(fn ($id) => $found->get($id))->filter()->values()
            )->resolve(request());
        }
        if (! empty($picks['reviews'])) {
            $found = \App\Models\Review::where('shop_id', $shop->id)->whereIn('id', $picks['reviews'])
                ->with(['reviewer:id,name,avatar_url,avatar_path', 'photos', 'booking:id,trade'])->get()->keyBy('id');
            $out['reviews'] = \App\Http\Resources\ReviewResource::collection(
                collect($picks['reviews'])->map(fn ($id) => $found->get($id))->filter()->values()
            )->resolve(request());
        }

        return $out;
    }

    /**
     * The owner's chosen items: only their own, in their order, without repeats. Items that are no
     * longer theirs or no longer showing (sold, deleted) are dropped quietly, so saving never fails
     * because something sold in the meantime. null goes back to automatic.
     */
    private static function mergePicks(array $current, array $input, Shop $shop): array
    {
        $picks = $current;
        foreach (self::PICK_LIMITS as $key => $limit) {
            if (! array_key_exists($key, $input)) {
                continue;
            }
            if ($input[$key] === null) {
                unset($picks[$key]);

                continue;
            }
            $ids = array_values(array_unique(array_map(fn ($v) => $key === 'products' || $key === 'services' ? (string) $v : (int) $v, $input[$key])));
            $mine = match ($key) {
                'products' => $shop->listings()->where('status', ListingStatus::Active)->whereIn('id', $ids)->pluck('id')->all(),
                'portfolio' => $shop->portfolio()->whereIn('id', $ids)->pluck('id')->all(),
                'packages' => $shop->packages()->whereIn('id', $ids)->pluck('id')->all(),
                'reviews' => \App\Models\Review::where('shop_id', $shop->id)->whereIn('id', $ids)->pluck('id')->all(),
                'services' => array_values(array_filter([$shop->trade, ...($shop->extra_trades ?? [])])),
            };
            $picks[$key] = array_slice(array_values(array_filter($ids, fn ($id) => in_array($id, $mine, false))), 0, $limit);
        }

        return $picks;
    }

    /** Photos placed on the page: only spots that exist, and only this business's photos or uploads. */
    private static function mergeImages(array $input, Shop $shop, ?Site $site): array
    {
        $out = [];
        foreach ($input as $slot => $img) {
            if (! is_string($slot) || ! preg_match(self::PHOTO_SLOT, $slot)) {
                throw ValidationException::withMessages(["images.{$slot}" => 'That photo spot doesn\'t exist.']);
            }
            if ($img === null) {
                continue;
            }
            $ref = (string) $img['ref'];
            $ok = match ($img['kind']) {
                'shop' => ctype_digit($ref) && $shop->photos()->whereKey((int) $ref)->exists(),
                'stock' => ctype_digit($ref) && \App\Models\StockPhoto::active()->whereKey((int) $ref)->exists(),
                default => $site !== null && str_starts_with($ref, "sites/{$site->id}/"),
            };
            if (! $ok) {
                throw ValidationException::withMessages(["images.{$slot}" => match ($img['kind']) {
                    'shop' => 'Choose one of your business photos.',
                    'stock' => 'That stock photo is no longer available. Choose another.',
                    default => 'Upload the photo again.',
                }]);
            }
            $out[$slot] = ['kind' => $img['kind'], 'ref' => $ref, 'x' => (int) ($img['x'] ?? 50), 'y' => (int) ($img['y'] ?? 50)];
        }

        return $out;
    }

    /** A section's design, if it's one that section has (anything else: the template's choice). */
    /** The owner's price list, tidied: no blank items, no repeats in a group, a cap on the total. */
    private static function mergePriceList(?array $in): ?array
    {
        if ($in === null) {
            return null;
        }
        $groups = [];
        $total = 0;
        foreach ($in['groups'] ?? [] as $g) {
            $seen = [];
            $items = [];
            foreach ($g['items'] ?? [] as $item) {
                $name = self::text($item['name'] ?? null);
                if ($name === null || isset($seen[mb_strtolower($name)])) {
                    continue;
                }
                $seen[mb_strtolower($name)] = true;
                $items[] = ['name' => $name, 'price' => isset($item['price']) ? (int) $item['price'] : null, 'unit' => self::text($item['unit'] ?? null)];
            }
            $total += count($items);
            $groups[] = ['name' => self::text($g['name'] ?? null), 'items' => $items];
        }
        if ($total > self::PRICE_LIST_MAX['items']) {
            throw ValidationException::withMessages(['priceList' => 'A price list can have up to '.self::PRICE_LIST_MAX['items'].' items.']);
        }

        return [
            'on' => (bool) ($in['on'] ?? false),
            'dates' => (bool) ($in['dates'] ?? true),
            'handover' => array_values(array_intersect(self::HANDOVERS, $in['handover'] ?? [])),
            'groups' => $groups,
        ];
    }

    /**
     * What a customer's counted items come to, priced from the live price list (never from what
     * the browser says). Items not on the list are dropped.
     *
     * @param  list<array{group?: ?string, name: string, qty: int}>  $picked
     * @return array{items: list<array{group: ?string, name: string, qty: int, price: ?int, unit: ?string}>, estimate: ?int, unpriced: bool}
     */
    public static function priceItems(?array $priceList, array $picked): array
    {
        $index = [];
        foreach ($priceList['groups'] ?? [] as $g) {
            foreach ($g['items'] as $item) {
                $index[mb_strtolower(($g['name'] ?? '').'|'.$item['name'])] = ['group' => $g['name'], ...$item];
            }
        }
        $items = [];
        $sum = 0;
        $priced = 0;
        $unpriced = false;
        foreach ($picked as $p) {
            $hit = $index[mb_strtolower(trim((string) ($p['group'] ?? '')).'|'.trim((string) $p['name']))] ?? null;
            if (! $hit) {
                continue;
            }
            $qty = max(1, min(99, (int) $p['qty']));
            $items[] = ['group' => $hit['group'], 'name' => $hit['name'], 'qty' => $qty, 'price' => $hit['price'], 'unit' => $hit['unit']];
            if ($hit['price'] === null) {
                $unpriced = true;
            } else {
                $sum += $hit['price'] * $qty;
                $priced++;
            }
        }

        return ['items' => $items, 'estimate' => $priced ? $sum : null, 'unpriced' => $unpriced];
    }

    private static function designOf(array $s): array
    {
        $design = $s['design'] ?? null;

        return $design !== null && in_array($design, self::SECTION_DESIGNS[$s['key']] ?? [], true) ? ['design' => $design] : [];
    }

    private static function text(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : null;

        return $value === '' ? null : $value;
    }

    /** 0803 123 4567, +234 803 123 4567 → 08031234567. */
    private static function phone(?string $value, string $field): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $value);
        if ($digits === '') {
            return null;
        }
        if (str_starts_with($digits, '234') && strlen($digits) === 13) {
            $digits = '0'.substr($digits, 3);
        }
        if (! preg_match('/^0[789][01]\d{8}$/', $digits)) {
            throw ValidationException::withMessages([$field => 'Enter a Nigerian phone number, e.g. 0803 123 4567.']);
        }

        return $digits;
    }

    /** "@adadesigns", "adadesigns" or a full link on the right site → a full https link. */
    private static function social(string $key, ?string $value, string $field): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        $spec = self::SOCIALS[$key];
        $name = $key === 'x' ? 'X' : ucfirst($key);

        if (preg_match('#^(https?://)?(www\.|m\.)?([a-z0-9.-]+)(/.*)?$#i', $value, $m) && str_contains($m[3], '.')) {
            $host = mb_strtolower($m[3]);
            $ok = collect($spec['hosts'])->contains(fn ($h) => $host === $h || str_ends_with($host, ".{$h}"));
            if (! $ok) {
                throw ValidationException::withMessages([$field => "That link isn't a {$name} link."]);
            }

            return 'https://'.preg_replace('#^https?://#i', '', $value);
        }

        $handle = ltrim($value, '@');
        if (! preg_match('/^[A-Za-z0-9._-]{1,60}$/', $handle)) {
            throw ValidationException::withMessages([$field => "Enter a {$name} username or a link to the page."]);
        }

        return $spec['base'].$handle;
    }
}
