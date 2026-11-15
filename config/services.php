<?php

return [

    /*
    | Third Party Services
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Shared secret the website sends with each request, so we can trust the visitor IP it forwards.
    'proxy' => [
        'key' => env('API_PROXY_KEY'),
    ],

    // "Continue with Google": must be the same Client ID the website uses.
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
    ],

];
