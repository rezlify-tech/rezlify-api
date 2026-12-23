<?php

/** "Fill with AI" for events and forms. With a Groq key it uses Groq first; otherwise the usual AI_PROVIDER. */
return [
    'groq_key' => env('GROQ_API_KEY'),
    'groq_model' => env('EVENT_AI_MODEL', 'qwen/qwen3.8-27b'),
];
