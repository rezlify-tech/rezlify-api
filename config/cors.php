<?php

/*
| Which websites may call this API from the browser.
| Set FRONTEND_URL in .env (comma-separate several, e.g. "https://rezlify.com,https://www.rezlify.com").
*/

$frontends = array_values(array_filter(array_map(
    'trim',
    explode(',', (string) env('FRONTEND_URL', 'http://localhost:3000'))
)));

return [

    'paths' => ['api/*', 'sanctum/csrf-cookie', 'broadcasting/auth'],

    'allowed_methods' => ['*'],

    'allowed_origins' => $frontends,

    // Vercel preview deployments, e.g. https://rezlify-web-git-feature-abc.vercel.app
    'allowed_origins_patterns' => env('CORS_ALLOW_VERCEL_PREVIEWS', false)
        ? ['#^https://rezlify-web-[a-z0-9-]+\.vercel\.app$#']
        : [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 3600,

    'supports_credentials' => false,

];
