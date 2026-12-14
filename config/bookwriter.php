<?php

return [
    // Who writes "Write it as a book": Gemini when GEMINI_API_KEY is set (the same key photo search uses), else Groq.
    // Set BOOK_WRITER=groq to force Groq, or BOOK_WRITER=mistral (with MISTRAL_API_KEY) to use Mistral.
    'provider' => env('BOOK_WRITER', 'auto'),

    // The most one Groq request may use (what we send plus the reply). The free plan allows 8,000 a minute.
    'groq_request_tokens' => (int) env('BOOK_WRITER_GROQ_REQUEST_TOKENS', 7400),

    // Which Gemini model writes the book. Only this feature uses it; photo search keeps AI_MODEL.
    'gemini_model' => env('BOOK_WRITER_GEMINI_MODEL', 'gemini-3-flash-preview'),

    // Mistral: the key from console.mistral.ai and the model that writes the book.
    'mistral_key' => env('MISTRAL_API_KEY'),
    'mistral_model' => env('BOOK_WRITER_MISTRAL_MODEL', 'mistral-small-latest'),
];
