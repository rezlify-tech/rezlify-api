<?php

namespace App\Support;

use App\Models\Shop;
use Illuminate\Validation\ValidationException;

/**
 * What a business webpage is made of, apart from what comes live from Rezlify
 * (products, services, packages, portfolio, reviews, lawyer details).
 *
 *   theme     color (a calm palette), mode (light/dark), layout (classic/bold/minimal)
 *   headline  the big line at the top (empty: the business name)
 *   about     a few paragraphs
 *   heroPhotoId  one of the business's own photos (no new uploads to check)
 *   sections  the order of the page and which parts are shown
 *   contact   WhatsApp, phone, email, opening hours, whether to show the address
 *   socials   Instagram, TikTok, Facebook, X, YouTube, LinkedIn (stored as full links)
 *   seo       the title and description Google and link previews show
 */
class SiteContent
{
    /** Calm colours only (the page's accent). Keys are what's stored; values are for the website. */
    public const COLORS = [
        'green' => '#0B6B45',
        'ink' => '#1F2933',
        'ocean' => '#1D5C8C',
        'plum' => '#6B3A6E',
        'clay' => '#A65A3A',
        'gold' => '#9A7B1C',
        'teal' => '#1E6E6A',
        'rose' => '#A33E5A',
    ];

    public const MODES = ['light', 'dark'];

    public const LAYOUTS = ['classic', 'bold', 'minimal'];

    /** Every section a page can have; which ones a business gets depends on what it does. */
    public const SECTIONS = ['about', 'products', 'services', 'packages', 'portfolio', 'lawyer', 'reviews', 'contact'];

    /** Social links: the sites allowed for each, and how a bare handle becomes a link. */
    public const SOCIALS = [
        'instagram' => ['hosts' => ['instagram.com'], 'base' => 'https://instagram.com/'],
        'tiktok' => ['hosts' => ['tiktok.com'], 'base' => 'https://www.tiktok.com/@'],
        'facebook' => ['hosts' => ['facebook.com', 'fb.com'], 'base' => 'https://facebook.com/'],
        'x' => ['hosts' => ['x.com', 'twitter.com'], 'base' => 'https://x.com/'],
        'youtube' => ['hosts' => ['youtube.com', 'youtu.be'], 'base' => 'https://youtube.com/@'],
        'linkedin' => ['hosts' => ['linkedin.com'], 'base' => 'https://www.linkedin.com/in/'],
    ];

    /** The sections this business can show, in a sensible default order. */
    public static function sectionsFor(Shop $shop): array
    {
        $isLawyer = $shop->relationLoaded('lawyer') ? $shop->lawyer !== null : $shop->lawyer()->exists();
        if ($isLawyer) {
            return ['about', 'lawyer', 'reviews', 'contact'];
        }
        if ($shop->offersServices()) {
            return array_values(array_filter(
                ['about', 'services', $shop->sellsPackages() ? 'packages' : null, 'portfolio', 'products', 'reviews', 'contact'],
            ));
        }

        return ['about', 'products', 'reviews', 'contact'];
    }

    /** A new page, filled in from the business page. */
    public static function defaults(Shop $shop): array
    {
        // Their account's number, if it's a Nigerian one we can use for calls and WhatsApp.
        $digits = preg_replace('/\D/', '', (string) $shop->user?->phone);
        $digits = str_starts_with($digits, '234') && strlen($digits) === 13 ? '0'.substr($digits, 3) : $digits;
        $phone = preg_match('/^0[789][01]\d{8}$/', $digits) ? $digits : null;

        return [
            'theme' => ['color' => 'green', 'mode' => 'light', 'layout' => 'classic'],
            'headline' => null,
            'about' => $shop->description ? mb_substr($shop->description, 0, 1500) : null,
            'heroPhotoId' => $shop->photos()->orderByDesc('is_cover')->orderBy('sort_order')->value('id'),
            'sections' => array_map(fn ($k) => ['key' => $k, 'on' => true], self::sectionsFor($shop)),
            'contact' => ['whatsapp' => $phone, 'phone' => $phone, 'email' => null, 'hours' => null, 'showAddress' => (bool) $shop->address],
            'socials' => array_fill_keys(array_keys(self::SOCIALS), null),
            'seo' => ['title' => null, 'description' => null],
        ];
    }

    /** Validation rules for saving the draft. */
    public static function rules(): array
    {
        return [
            'theme' => ['sometimes', 'array'],
            'theme.color' => ['sometimes', 'string', 'in:'.implode(',', array_keys(self::COLORS))],
            'theme.mode' => ['sometimes', 'string', 'in:'.implode(',', self::MODES)],
            'theme.layout' => ['sometimes', 'string', 'in:'.implode(',', self::LAYOUTS)],
            'headline' => ['sometimes', 'nullable', 'string', 'max:80'],
            'about' => ['sometimes', 'nullable', 'string', 'max:1500'],
            'heroPhotoId' => ['sometimes', 'nullable', 'integer'],
            'sections' => ['sometimes', 'array', 'max:'.count(self::SECTIONS)],
            'sections.*.key' => ['required_with:sections', 'string', 'in:'.implode(',', self::SECTIONS)],
            'sections.*.on' => ['required_with:sections', 'boolean'],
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
        ];
    }

    /**
     * Merges the changes into the current draft and tidies them: only this business's sections
     * and photos, phone numbers in one format, social handles turned into links.
     */
    public static function merge(array $current, array $input, Shop $shop): array
    {
        $next = $current;

        if (isset($input['theme'])) {
            $next['theme'] = array_merge($current['theme'] ?? [], array_intersect_key($input['theme'], array_flip(['color', 'mode', 'layout'])));
        }
        foreach (['headline', 'about'] as $text) {
            if (array_key_exists($text, $input)) {
                $value = is_string($input[$text]) ? trim($input[$text]) : null;
                $next[$text] = $value === '' ? null : $value;
            }
        }
        if (array_key_exists('heroPhotoId', $input)) {
            $id = $input['heroPhotoId'];
            if ($id !== null && ! $shop->photos()->whereKey($id)->exists()) {
                throw ValidationException::withMessages(['heroPhotoId' => 'Choose one of your business photos.']);
            }
            $next['heroPhotoId'] = $id;
        }
        if (isset($input['sections'])) {
            $allowed = self::sectionsFor($shop);
            $seen = [];
            $sections = [];
            foreach ($input['sections'] as $s) {
                if (in_array($s['key'], $allowed, true) && ! in_array($s['key'], $seen, true)) {
                    $sections[] = ['key' => $s['key'], 'on' => (bool) $s['on']];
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
        if (isset($input['contact'])) {
            $c = array_merge($current['contact'] ?? [], $input['contact']);
            // Only check what they changed (a number copied from their account may be in another format).
            foreach (['whatsapp', 'phone'] as $field) {
                if (array_key_exists($field, $input['contact'])) {
                    $c[$field] = self::phone($input['contact'][$field], "contact.{$field}");
                }
            }
            $c['email'] = isset($c['email']) && trim((string) $c['email']) !== '' ? mb_strtolower(trim($c['email'])) : null;
            $c['hours'] = isset($c['hours']) && trim((string) $c['hours']) !== '' ? trim($c['hours']) : null;
            $c['showAddress'] = (bool) ($c['showAddress'] ?? false);
            $next['contact'] = array_intersect_key($c, array_flip(['whatsapp', 'phone', 'email', 'hours', 'showAddress']));
        }
        if (isset($input['socials'])) {
            $socials = $current['socials'] ?? [];
            foreach (self::SOCIALS as $key => $_) {
                if (array_key_exists($key, $input['socials'])) {
                    $socials[$key] = self::social($key, $input['socials'][$key]);
                }
            }
            $next['socials'] = $socials;
        }
        if (isset($input['seo'])) {
            $seo = array_merge($current['seo'] ?? [], array_intersect_key($input['seo'], array_flip(['title', 'description'])));
            $next['seo'] = array_map(fn ($v) => is_string($v) && trim($v) !== '' ? trim($v) : null, $seo);
        }

        return $next;
    }

    /** What the website needs to draw the page (photo IDs become links). */
    public static function present(?array $content, Shop $shop): ?array
    {
        if ($content === null) {
            return null;
        }
        $photo = ! empty($content['heroPhotoId']) ? $shop->photos->firstWhere('id', $content['heroPhotoId']) : null;

        return array_merge($content, [
            'theme' => array_merge($content['theme'], ['accent' => self::COLORS[$content['theme']['color'] ?? 'green'] ?? self::COLORS['green']]),
            'heroPhotoUrl' => $photo?->url(),
        ]);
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
    private static function social(string $key, ?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        $spec = self::SOCIALS[$key];

        if (preg_match('#^(https?://)?(www\.|m\.)?([a-z0-9.-]+)(/.*)?$#i', $value, $m) && str_contains($m[3], '.')) {
            $host = mb_strtolower($m[3]);
            $ok = collect($spec['hosts'])->contains(fn ($h) => $host === $h || str_ends_with($host, ".{$h}"));
            if (! $ok) {
                throw ValidationException::withMessages(["socials.{$key}" => 'That link isn\'t a '.ucfirst($key).' link.']);
            }

            return 'https://'.preg_replace('#^https?://#i', '', $value);
        }

        $handle = ltrim($value, '@');
        if (! preg_match('/^[A-Za-z0-9._-]{1,60}$/', $handle)) {
            throw ValidationException::withMessages(["socials.{$key}" => 'Enter your '.ucfirst($key).' username or a link to your page.']);
        }

        return $spec['base'].$handle;
    }
}
