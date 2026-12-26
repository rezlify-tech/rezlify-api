<?php

namespace App\Support;

/** The kinds of section a page can hold. What each one looks like is chosen by its "variant". */
class SiteSectionTypes
{
    public const TYPES = [
        'hero', 'about', 'services', 'products', 'gallery', 'reviews', 'faq', 'contact', 'give', 'events',
        'team', 'pricing', 'stats', 'logos', 'steps', 'cta', 'text', 'map', 'sermons', 'ministries',
        'listings', 'menu', 'footer', 'booking',
        'categories', 'promos', 'sale', 'books', 'albums', 'social', 'signup',
        'rsvp', 'form',
        'video', 'hours', 'branches',
        'news', 'projects', 'policy',
        'timeline', 'beforeafter',
        'audio', 'downloads', 'countdown',
        'announcement', 'careers',
    ];

    /**
     * Names that would clash with our own addresses or that people could mistake for them.
     * meet and studio are Rezlify's own apps (meet.rezlify.com, studio.rezlify.com).
     */
    public const RESERVED_NAMES = [
        // Our own addresses and apps
        'www', 'api', 'app', 'apps', 'admin', 'staff', 'meet', 'studio', 'events', 'hub', 'dashboard', 'portal', 'console', 'rezlify', 'static', 'cdn', 'assets', 'img', 'images', 'files', 'media',
        // Pages and services on the marketplace
        'account', 'login', 'signin', 'signup', 'register', 'auth', 'billing', 'pay', 'payments', 'checkout', 'shop', 'store', 'shops', 'help', 'support', 'blog', 'docs', 'status', 'security', 'safety', 'verify', 'about', 'contact', 'terms', 'privacy', 'pricing',
        // Mail and server names
        'mail', 'email', 'smtp', 'imap', 'pop', 'webmail', 'ftp', 'ns1', 'ns2', 'mx', 'dev', 'test', 'staging', 'demo', 'sandbox',
    ];

    /** The colours an owner may change; each a #RRGGBB value. */
    public const COLOUR_KEYS = ['accent', 'button', 'button_text', 'background', 'text'];

    public const MAX_PAGES = 12;

    /** Websites one person may have. */
    public const MAX_SITES = 5;

    public const MAX_SECTIONS_PER_PAGE = 40;

    /** The most a section's words, photos and items may take up when saved. */
    public const MAX_CONTENT_BYTES = 60000;
}
