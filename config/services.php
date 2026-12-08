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

    // Customers paying for website orders (Paystack hosted checkout). No key: orders are settled directly with the business.
    'paystack' => [
        'secret_key' => env('PAYSTACK_SECRET_KEY'),
        'base_url' => env('PAYSTACK_BASE_URL', 'https://api.paystack.co'),
    ],

    // Identity and bank account checks for seller verification (see App\Services\Identity).
    'dojah' => [
        'app_id' => env('DOJAH_APP_ID'),
        'secret_key' => env('DOJAH_SECRET_KEY'),
        'base_url' => env('DOJAH_BASE_URL', 'https://sandbox.dojah.io'),
    ],

    // Voice calls: STUN finds a direct line, TURN relays when networks block it. See App\Support\IceServers.
    'turn' => [
        'stun_urls' => env('STUN_URLS', 'stun:stun.l.google.com:19302,stun:stun1.l.google.com:19302'),
        'urls' => env('TURN_URLS'),
        'secret' => env('TURN_SECRET'),
        'username' => env('TURN_USERNAME'),
        'credential' => env('TURN_CREDENTIAL'),
        'ttl' => (int) env('TURN_TTL', 3600),
    ],

    // "Continue with Google": must be the same Client ID the website uses.
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
    ],

];
