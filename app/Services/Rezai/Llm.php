<?php

namespace App\Services\Rezai;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** One long text answer from any of the providers, with what it used. */
class Llm
{
    private const OPENAI_LIKE = [
        'openai' => 'https://api.openai.com/v1',
        'mistral' => 'https://api.mistral.ai/v1',
        'groq' => 'https://api.groq.com/openai/v1',
    ];

    /** @return list<string> providers that have a key */
    public static function providers(): array
    {
        return array_keys(array_filter(config('rezai.keys'), fn ($key) => filled($key)));
    }

    /** @return list<string> model names this key can use */
    public static function models(string $provider): array
    {
        $names = match ($provider) {
            'gemini' => collect(self::ok(self::http($provider)->get('https://generativelanguage.googleapis.com/v1beta/models', ['pageSize' => 200]), $provider)->json('models', []))
                ->filter(fn ($m) => in_array('generateContent', $m['supportedGenerationMethods'] ?? [], true))
                ->map(fn ($m) => Str::after($m['name'], 'models/')),
            'claude' => collect(self::ok(self::http($provider)->get('https://api.anthropic.com/v1/models', ['limit' => 100]), $provider)->json('data', []))->pluck('id'),
            default => collect(self::ok(self::http($provider)->get(self::base($provider).'/models'), $provider)->json('data', []))->pluck('id'),
        };

        return $names->sort()->values()->all();
    }

    /**
     * @param  string  $model  "provider:model"
     * @param  \Closure(string): void|null  $onText  told what has been written so far, as it is written (Gemini)
     * @param  string|null  $thinking  low, medium or high (Gemini 3 and later)
     * @param  list<array{label: string, mime: string, data: string}>  $images  pictures to look at, as base64
     * @return array{text: string, input: int, output: int}
     */
    public static function write(string $model, string $system, string $prompt, ?\Closure $onText = null, ?string $thinking = null, array $images = []): array
    {
        [$provider, $name] = array_pad(explode(':', $model, 2), 2, '');
        if (! in_array($provider, self::providers(), true) || $name === '') {
            throw new RezaiProblem('Choose a model as provider:model. Providers with a key: '.(implode(', ', self::providers()) ?: 'none').'.');
        }
        $max = (int) config('rezai.max_output_tokens');

        if ($provider === 'gemini') {
            $url = 'https://generativelanguage.googleapis.com/v1beta/models/'.rawurlencode($name);
            $body = [
                'systemInstruction' => ['parts' => [['text' => $system]]],
                'contents' => [['role' => 'user', 'parts' => [['text' => $prompt], ...collect($images)->flatMap(fn ($i) => [
                    ['text' => $i['label']], ['inlineData' => ['mimeType' => $i['mime'], 'data' => $i['data']]],
                ])->all()]]],
                'generationConfig' => ['maxOutputTokens' => $max],
            ];
            if ($thinking && preg_match('/^gemini-([3-9]|\d\d)/', $name)) {
                $body['generationConfig']['thinkingConfig'] = ['thinkingLevel' => $thinking];
            }
            if ($onText) {
                return self::stream($url.':streamGenerateContent?alt=sse', $body, $onText);
            }
            $res = self::ok(self::http($provider)->post($url.':generateContent', $body), $provider);
            $text = collect($res->json('candidates.0.content.parts', []))->reject(fn ($p) => ! empty($p['thought']))->pluck('text')->implode('');
            $cut = $res->json('candidates.0.finishReason') === 'MAX_TOKENS';
            $used = [(int) $res->json('usageMetadata.promptTokenCount'), (int) $res->json('usageMetadata.candidatesTokenCount') + (int) $res->json('usageMetadata.thoughtsTokenCount')];
        } elseif ($provider === 'claude') {
            $res = self::ok(self::http($provider)->post('https://api.anthropic.com/v1/messages', [
                'model' => $name,
                'max_tokens' => $max,
                'system' => $system,
                'messages' => [['role' => 'user', 'content' => $images === [] ? $prompt : [['type' => 'text', 'text' => $prompt], ...collect($images)->flatMap(fn ($i) => [
                    ['type' => 'text', 'text' => $i['label']], ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $i['mime'], 'data' => $i['data']]],
                ])->all()]]],
            ]), $provider);
            $text = collect($res->json('content', []))->where('type', 'text')->pluck('text')->implode('');
            $cut = $res->json('stop_reason') === 'max_tokens';
            $used = [(int) $res->json('usage.input_tokens'), (int) $res->json('usage.output_tokens')];
        } else {
            $limit = $provider === 'openai' ? 'max_completion_tokens' : 'max_tokens';
            $res = self::ok(self::http($provider)->post(self::base($provider).'/chat/completions', [
                'model' => $name,
                $limit => $max,
                'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $images === [] ? $prompt : [['type' => 'text', 'text' => $prompt], ...collect($images)->flatMap(fn ($i) => [
                    ['type' => 'text', 'text' => $i['label']], ['type' => 'image_url', 'image_url' => ['url' => 'data:'.$i['mime'].';base64,'.$i['data']]],
                ])->all()]]],
            ]), $provider);
            $content = $res->json('choices.0.message.content');
            $text = is_array($content) ? collect($content)->where('type', 'text')->pluck('text')->implode('') : (string) $content;
            $cut = $res->json('choices.0.finish_reason') === 'length';
            $used = [(int) $res->json('usage.prompt_tokens'), (int) $res->json('usage.completion_tokens')];
        }

        if ($cut) {
            throw new RezaiProblem("The answer was cut off before the website was finished ({$used[1]} tokens written). Try a smaller request or another model.");
        }

        if ($onText) {
            $onText($text);
        }

        return ['text' => $text, 'input' => $used[0], 'output' => $used[1]];
    }

    /**
     * Gemini's answer, followed as it arrives. This goes through cURL like every other call: PHP's own
     * downloader (Guzzle's "stream" option) could not open the connection on our server.
     *
     * @return array{text: string, input: int, output: int}
     */
    private static function stream(string $url, array $body, \Closure $onText): array
    {
        $start = ['buffer' => '', 'text' => '', 'finish' => null, 'input' => 0, 'output' => 0];
        $live = $start;
        $file = fopen('php://temp', 'w+b');
        Tap::on($file, function (string $chunk) use (&$live, $onText) {
            $before = strlen($live['text']);
            self::events($chunk, $live);
            if (strlen($live['text']) > $before) {
                $onText($live['text']);
            }
        });

        $res = self::ok(self::http('gemini')->sink($file)->post($url, $body), 'gemini');

        // The whole answer once more, so the result never depends on how it was cut into pieces.
        $got = $start;
        self::events($res->body()."\n", $got);
        if ($got['finish'] === 'MAX_TOKENS') {
            throw new RezaiProblem("The answer was cut off before the website was finished ({$got['output']} tokens written). Try a smaller request.");
        }
        if ($got['finish'] === null) {
            throw new RezaiProviderProblem('gemini stopped answering before it finished.');
        }

        return ['text' => $got['text'], 'input' => $got['input'], 'output' => $got['output']];
    }

    /** Adds the complete "data:" lines of a piece to what has been read so far. */
    private static function events(string $piece, array &$got): void
    {
        $got['buffer'] .= $piece;
        while (($end = strpos($got['buffer'], "\n")) !== false) {
            $line = trim(substr($got['buffer'], 0, $end));
            $got['buffer'] = substr($got['buffer'], $end + 1);
            if (! str_starts_with($line, 'data:') || ! is_array($part = json_decode(trim(substr($line, 5)), true))) {
                continue;
            }
            $got['text'] .= collect(data_get($part, 'candidates.0.content.parts', []))->reject(fn ($p) => ! empty($p['thought']))->pluck('text')->implode('');
            $got['finish'] = data_get($part, 'candidates.0.finishReason', $got['finish']);
            $got['input'] = (int) data_get($part, 'usageMetadata.promptTokenCount', $got['input']);
            $written = (int) data_get($part, 'usageMetadata.candidatesTokenCount', 0) + (int) data_get($part, 'usageMetadata.thoughtsTokenCount', 0);
            $got['output'] = $written ?: $got['output'];
        }
    }

    private static function base(string $provider): string
    {
        return self::OPENAI_LIKE[$provider] ?? throw new RezaiProblem("Unknown provider: {$provider}.");
    }

    private static function http(string $provider): PendingRequest
    {
        $key = (string) config("rezai.keys.{$provider}");
        $http = Http::timeout((int) config('rezai.timeout'))->acceptJson();

        return match ($provider) {
            'gemini' => $http->withHeaders(['x-goog-api-key' => $key]),
            'claude' => $http->withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01']),
            default => $http->withToken($key),
        };
    }

    private static function ok(Response $res, string $provider): Response
    {
        if (! $res->successful()) {
            throw new RezaiProviderProblem("{$provider} said {$res->status()}: ".Str::limit($res->body(), 300));
        }

        return $res;
    }
}
