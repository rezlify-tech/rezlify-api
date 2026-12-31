<?php

/** Websites people bring themselves: paste or upload, served by nginx as plain files. */
return [
    // A site's address is name.{domain}.
    'domain' => env('HOSTING_DOMAIN', 'sites.rezlify.com'),

    // Where the files are kept. nginx serves {path}/{name}/live.
    'path' => env('HOSTING_PATH', storage_path('app/hosted')),

    'max_bytes' => 30 * 1024 * 1024,
    'max_paste_bytes' => 2 * 1024 * 1024,
    'max_files' => 1500,
    'sites_per_user' => 5,
    'versions_kept' => 5,

    // Publishing stops when the server's disk has less than this free.
    'min_free_bytes' => 5 * 1024 * 1024 * 1024,
];
