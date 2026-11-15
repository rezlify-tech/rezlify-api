<?php

/*
| Rezlify app settings that belong in code (not the settings table).
| Values that change often (fees, auto-release hours) live in the settings table instead.
*/

return [

    // Order references look like RZ-7KQ2M9. Must match the website's site.ts.
    'order_prefix' => env('ORDER_PREFIX', 'RZ'),

    'listings' => [
        // true: new ads go live straight away (handy locally). false: they wait for a moderator.
        'auto_approve' => (bool) env('LISTINGS_AUTO_APPROVE', false),
        // Where photos are stored: "public" locally, "r2" (Cloudflare) in production.
        'disk' => env('LISTINGS_DISK', 'public'),
        'per_page' => 24,
        'max_photos' => 10,
        'photo_max_kb' => 10240,  // 10MB upload limit per photo
        'photo_max_px' => 1600,   // longest side after resizing
        'photo_quality' => 80,
    ],

];
