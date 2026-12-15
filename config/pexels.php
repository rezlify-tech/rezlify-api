<?php

return [
    // Free key from pexels.com/api. Keep it in the API server's .env only.
    'key' => env('PEXELS_API_KEY'),
    'base_url' => env('PEXELS_BASE_URL', 'https://api.pexels.com/v1'),
];
