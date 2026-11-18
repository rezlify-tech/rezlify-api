<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Talks to the AI provider chosen in .env (AI_PROVIDER = claude | openai | gemini).
 * Every feature asks for an answer in a fixed shape (a "tool" with a JSON schema), so replies
 * can be checked before use. Images are optional base64 JPEGs.
 *
 * If the provider says we're out of credit or over the limit, AI features pause for a while
 * (their buttons hide) and everything carries on without AI. It then tries again by itself.
 */
class AiClient
{
    /** How long AI features stay paused after "out of credit" / "limit reached". */
    public const PAUSE_MINUTES = 30;

    private const PAUSE_KEY = 'ai:paused';

    /** On when the chosen provider has a key and isn't paused for credit or limits. */
    public static function enabled(): bool
    {
        return filled(self::key()) && ! Cache::has(self::PAUSE_KEY);
    }

    /** Why AI is paused right now (for logs and admins), or null. */
    public static function pausedBecause(): ?string
    {
        return Cache::get(self::PAUSE_KEY);
    }

    public static function provider(): string
    {
        $p = (string) config('rezlify.ai.provider', 'claude');

        return in_array($p, ['claude', 'openai', 'gemini'], true) ? $p : 'claude';
    }

    private static function key(): ?string
    {
        return match (self::provider()) {
            'openai' => config('rezlify.ai.openai_key'),
            'gemini' => config('rezlify.ai.gemini_key'),
            default => config('rezlify.ai.anthropic_key'),
        };
    }

    private static function model(): string
    {
        return (string) (config('rezlify.ai.model') ?: config('rezlify.ai.default_models.'.self::provider()));
    }

    /**
     * Ask for an answer shaped like $schema. Returns the answer, or null if the AI gave none.
     *
     * @param  list<string>  $images  base64 JPEGs
     */
    public function ask(string $prompt, string $tool, string $toolDescription, array $schema, array $images = [], int $maxTokens = 1200): ?array
    {
        return match (self::provider()) {
            'openai' => $this->askOpenAi($images, $prompt, $tool, $toolDescription, $schema),
            'gemini' => $this->askGemini($images, $prompt, $tool, $toolDescription, $schema),
            default => $this->askClaude($images, $prompt, $tool, $toolDescription, $schema, $maxTokens),
        };
    }

    /** @param  list<string>  $images  base64 JPEGs */
    private function askClaude(array $images, string $prompt, string $tool, string $toolDescription, array $schema, int $maxTokens): ?array
    {
        $content = array_map(fn ($b64) => ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => $b64]], $images);
        $content[] = ['type' => 'text', 'text' => $prompt];

        $res = Http::withHeaders(['x-api-key' => (string) self::key(), 'anthropic-version' => '2023-06-01'])
            ->timeout(45)
            ->post('https://api.anthropic.com/v1/messages', [
                'model' => self::model(),
                'max_tokens' => $maxTokens,
                'tools' => [['name' => $tool, 'description' => $toolDescription, 'input_schema' => $schema]],
                'tool_choice' => ['type' => 'tool', 'name' => $tool],
                'messages' => [['role' => 'user', 'content' => $content]],
            ]);
        $this->ensureOk($res, 'Claude');

        return collect($res->json('content', []))->firstWhere('type', 'tool_use')['input'] ?? null;
    }

    private function askOpenAi(array $images, string $prompt, string $tool, string $toolDescription, array $schema): ?array
    {
        $content = [['type' => 'text', 'text' => $prompt]];
        foreach ($images as $b64) {
            $content[] = ['type' => 'image_url', 'image_url' => ['url' => "data:image/jpeg;base64,{$b64}"]];
        }

        $res = Http::withToken((string) self::key())
            ->timeout(45)
            ->post('https://api.openai.com/v1/chat/completions', [
                'model' => self::model(),
                'messages' => [['role' => 'user', 'content' => $content]],
                'tools' => [['type' => 'function', 'function' => [
                    'name' => $tool,
                    'description' => $toolDescription,
                    'parameters' => $schema,
                ]]],
                'tool_choice' => ['type' => 'function', 'function' => ['name' => $tool]],
            ]);
        $this->ensureOk($res, 'OpenAI');

        $args = $res->json('choices.0.message.tool_calls.0.function.arguments');

        return is_string($args) ? json_decode($args, true) : null;
    }

    private function askGemini(array $images, string $prompt, string $tool, string $toolDescription, array $schema): ?array
    {
        $parts = array_map(fn ($b64) => ['inline_data' => ['mime_type' => 'image/jpeg', 'data' => $b64]], $images);
        $parts[] = ['text' => $prompt];

        $res = Http::withHeaders(['x-goog-api-key' => (string) self::key()])
            ->timeout(45)
            ->post('https://generativelanguage.googleapis.com/v1beta/models/'.rawurlencode(self::model()).':generateContent', [
                'contents' => [['role' => 'user', 'parts' => $parts]],
                'tools' => [['functionDeclarations' => [[
                    'name' => $tool,
                    'description' => $toolDescription,
                    'parameters' => $schema,
                ]]]],
                'toolConfig' => ['functionCallingConfig' => ['mode' => 'ANY', 'allowedFunctionNames' => [$tool]]],
            ]);
        $this->ensureOk($res, 'Gemini');

        $call = collect($res->json('candidates.0.content.parts', []))->first(fn ($p) => isset($p['functionCall']));

        return $call['functionCall']['args'] ?? null;
    }

    private function ensureOk(\Illuminate\Http\Client\Response $res, string $name): void
    {
        if ($res->successful()) {
            return;
        }

        $body = Str::limit($res->body(), 300);

        // Out of credit, over the free limit, or the key was turned off: pause AI features
        // instead of failing for every visitor, and say so once in the log.
        $outOfCredit = in_array($res->status(), [402, 429], true)
            || ($res->status() === 403)
            || ($res->status() === 400 && Str::contains(strtolower($body), ['credit balance', 'billing', 'quota']));
        if ($outOfCredit) {
            $reason = "{$name} said {$res->status()} (credit or limit). AI features paused for ".self::PAUSE_MINUTES.' minutes.';
            if (Cache::add(self::PAUSE_KEY, $reason, now()->addMinutes(self::PAUSE_MINUTES))) {
                Log::warning($reason.' '.$body);
            }
            throw new AiUnavailable($reason);
        }

        throw new RuntimeException("{$name} API error ".$res->status().': '.$body);
    }
}
