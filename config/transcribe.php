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
        // The writing model that tidies a transcript. Check console.groq.com/docs/models for what is free today.
        'chat_model' => env('GROQ_CHAT_MODEL', 'openai/gpt-oss-20b'),
    ],

    // Each piece sent for transcribing is this long, so it stays well under the service's file size limit.
    'chunk_seconds' => 600,

    // The tidy sends the sermon to the writing model in pieces about this many words long.
    'tidy_window_words' => 700,

    // The longest recording that can be turned into a book, in seconds (4 hours unless TRANSCRIBE_MAX_SECONDS says otherwise).
    // The free tier allows two hours of audio per hour, so a very long recording takes a while: it waits and carries on.
    'max_seconds' => (int) env('TRANSCRIBE_MAX_SECONDS', 14400),
];
