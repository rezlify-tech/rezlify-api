<?php

/*
| Turning a recording into text. Only the server's .env holds the key; never put it in the website or in a chat.
| TRANSCRIBE_DRIVER: groq (free tier, Whisper) or none (switches it off).
*/
return [
    'driver' => env('TRANSCRIBE_DRIVER', 'groq'),

    'groq' => [
        'key' => env('GROQ_API_KEY'),
        'base_url' => env('GROQ_BASE_URL', 'https://api.groq.com/openai/v1'),
        'model' => env('GROQ_WHISPER_MODEL', 'whisper-large-v3-turbo'),
    ],

    // Each piece sent for transcribing is this long, so it stays well under the service's file size limit.
    'chunk_seconds' => 600,

    // The longest recording that can be turned into a book, in seconds. The free tier allows two hours of audio per hour.
    'max_seconds' => 7200,
];
