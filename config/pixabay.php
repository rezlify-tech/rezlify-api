<?php

return [
    // Free key from pixabay.com/api/docs. Keep it in the API server's .env only.
    'key' => env('PIXABAY_API_KEY'),
    'base_url' => env('PIXABAY_BASE_URL', 'https://pixabay.com/api/'),
];
