<?php

return [
    // Free access key from unsplash.com/developers. Keep it in the server .env only.
    'key' => env('UNSPLASH_ACCESS_KEY'),
    'base_url' => env('UNSPLASH_BASE_URL', 'https://api.unsplash.com'),
];
