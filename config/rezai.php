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
    'max_output_tokens' => (int) env('REZAI_MAX_OUTPUT_TOKENS', 48000),
    'timeout' => 600,
    'max_files' => 20,
    'max_bytes' => 2 * 1024 * 1024,
    'max_photos' => 12,
];
