<?php

/** Rezlify AI, the website builder that writes real pages. Keys are the ones the API already uses. */
return [
    // "provider:model", e.g. the one that wins the test. List what your keys can use with: php artisan rezai:models
    'model' => env('REZAI_MODEL'),
    'keys' => [
        'gemini' => env('GEMINI_API_KEY'),
        'claude' => env('ANTHROPIC_API_KEY'),
        'openai' => env('OPENAI_API_KEY'),
        'mistral' => env('MISTRAL_API_KEY'),
        'groq' => env('GROQ_API_KEY'),
    ],
    // Where people use it: Paystack sends them back here.
    'url' => env('REZAI_URL', 'https://ai.rezlify.com'),
    // Used when the model above is busy, out of quota or silent. Empty means no second try.
    'fallback' => env('REZAI_FALLBACK_MODEL'),
    // Seconds of silence before the first model is given up on.
    'patience' => (int) env('REZAI_PATIENCE', 180),
    'max_output_tokens' => (int) env('REZAI_MAX_OUTPUT_TOKENS', 48000),
    'timeout' => 600,
    // true once the rezai-worker service runs on the server (see deploy/rezai-worker@.service).
    'queue' => (bool) env('REZAI_QUEUE', false),
    // How hard Gemini thinks before writing: low, medium or high. Empty leaves it to the model.
    'thinking' => env('REZAI_THINKING'),
    // A change to a finished website is a smaller job, so it starts writing much sooner.
    'thinking_changes' => env('REZAI_THINKING_CHANGES', 'low'),
    'max_files' => 20,
    'max_bytes' => 2 * 1024 * 1024,
    'max_photos' => 12,
    // Where unpublished websites are kept, and how many versions can be undone to.
    'path' => env('REZAI_PATH', storage_path('app/rezai')),
    'versions_kept' => 5,
    // Free while there is no payment yet: builds and changes a person can ask for in a day.
    'daily_limit' => (int) env('REZAI_DAILY_LIMIT', 10),
    'projects_per_user' => 20,
    // Plans a person can ask for in a day. A plan builds nothing and costs no build.
    'daily_plans' => (int) env('REZAI_DAILY_PLANS', 15),
];
