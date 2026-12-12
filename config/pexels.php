<?php

/*
| Stock photos for the website builder, from Pexels (https://www.pexels.com/api/).
| Put the key in the server's .env as PEXELS_API_KEY. Without it the picker says stock photos are not switched on.
*/

return [
    'key' => env('PEXELS_API_KEY'),
    'base_url' => env('PEXELS_BASE_URL', 'https://api.pexels.com/v1'),
];
