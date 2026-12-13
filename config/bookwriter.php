<?php

return [
    // Who writes "Write it as a book": Gemini when GEMINI_API_KEY is set (the same key photo search uses), else Groq.
    // Set BOOK_WRITER=groq to force Groq.
    'provider' => env('BOOK_WRITER', 'auto'),

    // Which Gemini model writes the book. Only this feature uses it; photo search keeps AI_MODEL.
    'gemini_model' => env('BOOK_WRITER_GEMINI_MODEL', 'gemini-3-flash-preview'),
];
