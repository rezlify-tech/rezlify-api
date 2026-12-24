<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/** One question to Groq, answered as JSON in the shape given. */
class GroqJson
{
    public static function enabled(): bool
    {
        return filled(config('eventai.groq_key'));
    }

    public static function ask(string $prompt, array $schema, int $maxTokens = 3000): array
    {
        $res = Http::withToken((string) config('eventai.groq_key'))->timeout(30)->post('https://api.groq.com/openai/v1/chat/completions', [
            'model' => (string) config('eventai.groq_model'),
            'messages' => [['role' => 'user', 'content' => $prompt."\n\nReply with one JSON object only, in this shape (JSON Schema):\n".json_encode($schema)]],
            'response_format' => ['type' => 'json_object'],
            'reasoning_effort' => 'none',
            'max_completion_tokens' => $maxTokens,
        ]);
        if (! $res->successful()) {
            throw new RuntimeException('Groq API error '.$res->status().': '.Str::limit($res->body(), 300));
        }

        $answer = json_decode((string) $res->json('choices.0.message.content'), true);

        return is_array($answer) ? $answer : throw new RuntimeException('Groq gave no usable answer.');
    }
}
