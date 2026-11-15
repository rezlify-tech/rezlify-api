<?php

/*
| Rezlify app settings that belong in code (not the settings table).
| Values that change often (fees, auto-release hours) live in the settings table instead.
*/

return [

    // Order references look like RZ-7KQ2M9. Must match the website's site.ts.
    'order_prefix' => env('ORDER_PREFIX', 'RZ'),

    'listings' => [
        // How new ads are approved:
        //   "auto"   every ad goes live straight away (handy while developing)
        //   "smart"  ads go live straight away unless a risk check flags them; flagged ads wait for a moderator
        //   "manual" every ad waits for a moderator
        // (The older LISTINGS_AUTO_APPROVE=true still works and means "auto".)
        'approval' => env('LISTINGS_APPROVAL', env('LISTINGS_AUTO_APPROVE') ? 'auto' : 'smart'),
        // Where photos are stored: "public" locally, "r2" (Cloudflare) in production.
        'disk' => env('LISTINGS_DISK', 'public'),
        'per_page' => 24,
        'max_photos' => 10,
        'photo_max_kb' => 10240,  // 10MB upload limit per photo
        'photo_max_px' => 1600,   // longest side after resizing
        'photo_quality' => 80,
    ],

];
