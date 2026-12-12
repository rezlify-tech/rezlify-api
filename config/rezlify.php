<?php

/*
| Rezlify app settings that belong in code (not the settings table).
| Values that change often (fees, auto-release hours) live in the settings table instead.
*/

return [

    // Order references look like RZ-7KQ2M9. Must match the website's site.ts.
    'order_prefix' => env('ORDER_PREFIX', 'RZ'),

    // The feed: posts by approved businesses and artisans.
    'posts' => [
        'max_photos' => (int) env('POSTS_MAX_PHOTOS', 6),
        'per_day' => (int) env('POSTS_PER_DAY', 5),
        'comments_per_day' => (int) env('POST_COMMENTS_PER_DAY', 60),
    ],

    // The website's address, for links in emails. https://rezlify.com in production.
    'web_url' => rtrim(env('WEB_URL', 'http://localhost:3000'), '/'),

    // Video meetings' own address (meet.rezlify.com). Empty: {web_url}/meet, which the live
    // website forwards to the meet address anyway.
    'meet_url' => rtrim((string) env('MEET_URL', ''), '/'),

    // Who gets admin emails (new business account requests, …). Comma-separated in .env to add more:
    // ADMIN_EMAILS=myrezlify@gmail.com,someone@rezlify.com
    // Where businesses send renewal payments by bank transfer (until online payments are live).
    'business_bank' => [
        'name' => env('BUSINESS_BANK_NAME'),
        'account_number' => env('BUSINESS_BANK_ACCOUNT_NUMBER'),
        'account_name' => env('BUSINESS_BANK_ACCOUNT_NAME'),
    ],

    /*
    | The admin app (radiustechdash.rezlify.com). Staff sign in there with their password plus a 6-digit
    | code sent to their email. Once every admin page has moved there, set ADMIN_REQUIRE_2FA=true:
    | then the admin API only accepts sessions from that sign-in (not the main website's).
    */
    'admin' => [
        'require_2fa' => (bool) env('ADMIN_REQUIRE_2FA', false),
        'session_hours' => (int) env('ADMIN_SESSION_HOURS', 12),
        'app_url' => env('ADMIN_APP_URL', 'https://radiustechdash.rezlify.com'),
    ],

    'admin_emails' => array_values(array_filter(array_map('trim', explode(',', (string) env('ADMIN_EMAILS', 'myrezlify@gmail.com'))))),

    // "Fill in from a photo" on the sell form: an AI looks at the photo and suggests the ad's details.
    // Works with Claude (Anthropic), GPT (OpenAI) or Gemini (Google): set AI_PROVIDER and that provider's key.
    // AI_MODEL is optional; each provider has a quality-first default below.
    'ai' => [
        'provider' => env('AI_PROVIDER', 'claude'), // claude | openai | gemini
        'model' => env('AI_MODEL'),
        'anthropic_key' => env('ANTHROPIC_API_KEY'),
        'openai_key' => env('OPENAI_API_KEY'),
        'gemini_key' => env('GEMINI_API_KEY'),
        'default_models' => [
            'claude' => 'claude-sonnet-5-5',
            'openai' => 'gpt-5',
            'gemini' => 'gemini-3-flash-preview',
        ],
        // Per seller, to keep costs predictable.
        'suggestions_per_day' => (int) env('AI_SUGGESTIONS_PER_DAY', 20),
        // "Fill in with AI" on a website: per owner, to keep costs predictable.
        'site_fills_per_day' => (int) env('AI_SITE_FILLS_PER_DAY', 6),
        // Search with a photo: per person (signed in or not) and for the whole site.
        'photo_searches_per_day' => (int) env('AI_PHOTO_SEARCHES_PER_DAY', 10),
        'photo_searches_per_day_total' => (int) env('AI_PHOTO_SEARCHES_PER_DAY_TOTAL', 500),
        // "Describe your problem" on Book an artisan: per person and for the whole site.
        'artisan_matches_per_day' => (int) env('AI_ARTISAN_MATCHES_PER_DAY', 30),
        'artisan_matches_per_day_total' => (int) env('AI_ARTISAN_MATCHES_PER_DAY_TOTAL', 2000),
    ],

    'emails' => [
        // Email about a new chat message only if the person hasn't been on the site for this long…
        'chat_if_away_minutes' => 5,
        // …and at most once per chat in this window, so a busy chat doesn't flood their inbox.
        'chat_once_per_minutes' => 30,
    ],

    'site_orders' => [
        // How long a customer has to finish paying before the order is cancelled and the stock goes back.
        'payment_expires_minutes' => (int) env('SITE_ORDER_PAYMENT_MINUTES', 30),
        // Where business websites live. {name} is the business's address name. Locally: http://localhost:3000/site-render/{name}
        'site_url' => env('SITES_URL_TEMPLATE', 'https://{name}.rezlify.com'),
    ],

    'payments' => [
        // "vfd" in production; "fake" for local testing (pay with the simulate button). Never fake in production.
        'provider' => env('PAYMENT_PROVIDER', 'fake'),
        // How businesses are paid for website orders: "provider" (the one above) or "paystack" (Paystack Transfers).
        'site_payouts' => env('SITE_PAYOUT_PROVIDER', 'provider'),
        // How long a buyer has to pay before the order is cancelled and the item goes back on sale.
        'expires_minutes' => (int) env('PAYMENT_EXPIRES_MINUTES', 30),
        // Wrong release codes allowed before the code is locked (the buyer confirms in the app instead).
        'release_code_attempts' => 5,
        // Local testing only: make payouts/refunds fail, to see the retry path.
        'fake_transfers_fail' => (bool) env('FAKE_TRANSFERS_FAIL', false),
    ],

    'verification' => [
        // Seller verification (ID check + bank account): the starting value only.
        // Admins switch it on and off in Admin → Settings.
        'open' => (bool) env('VERIFICATION_OPEN', false),
        // "dojah" for real checks, "fake" for local testing without keys (never allowed in production).
        'provider' => env('IDENTITY_PROVIDER', 'fake'),
        // Lowest selfie match confidence (0–100) we accept, even if the provider says "match".
        'min_selfie_score' => (float) env('IDENTITY_MIN_SELFIE_SCORE', 70),
        // Lowest liveness score (0–100) we accept. Stricter than Dojah's own 50, because Buy now moves money.
        'min_liveness_score' => (float) env('IDENTITY_MIN_LIVENESS_SCORE', 70),
        'fake_liveness_score' => (float) env('FAKE_LIVENESS_SCORE', 95),
        // Names the fake provider returns, so you can test with your own name.
        'fake_first_name' => env('FAKE_IDENTITY_FIRST_NAME', 'Ada'),
        'fake_last_name' => env('FAKE_IDENTITY_LAST_NAME', 'Okafor'),
    ],

    'chat' => [
        // How long after sending you can still "delete for everyone".
        'unsend_minutes' => (int) env('CHAT_UNSEND_MINUTES', 60),
    ],

    'galleries' => [
        // Pictures a project may hold before it needs paying for.
        'free_photos' => (int) env('GALLERY_FREE_PHOTOS', 20),
    ],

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
