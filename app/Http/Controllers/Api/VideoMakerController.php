<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Transcribe\BookWriter;
use App\Services\Transcribe\TranscribeFailed;
use App\Support\AppSettings;
use App\Support\Bible;
use App\Support\VideoKinds;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The video maker's server side: the AI writes the script, and clips are found on Pixabay (the key stays here).
 * The video itself is put together in the person's own browser.
 *
 *   POST /api/me/videos/script  {kind, prompt, length}   the scenes: words and what to film behind them
 *   GET  /api/me/videos/clips?q=&page=                  one page of free stock clips
 */
class VideoMakerController extends Controller
{
    private const CLIPS_PER_PAGE = 12;

    public function script(Request $request, BookWriter $writer): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', 'string', Rule::in(VideoKinds::keys())],
            'prompt' => ['required', 'string', 'min:10', 'max:1500'],
            'length' => ['nullable', 'integer', Rule::in(array_keys(VideoKinds::LENGTHS))],
        ], [
            'kind.required' => 'Choose what kind of video it is.',
            'prompt.required' => 'Tell us what the video is about.',
            'prompt.min' => 'Tell us a little more about the video: at least a sentence.',
        ]);

        $perPerson = (int) AppSettings::get('video_ai_daily_person');
        $everyone = (int) AppSettings::get('video_ai_daily_all');
        if ($perPerson < 1 || $everyone < 1 || ! BookWriter::enabled()) {
            return response()->json(['message' => 'The video writer is switched off for now. Please try again later.'], 503);
        }

        $day = now()->format('Y-m-d');
        $mineKey = 'videoscript:'.$request->user()->id.':'.$day;
        $allKey = 'videoscript:all:'.$day;
        if ((int) Cache::get($mineKey, 0) >= $perPerson) {
            throw ValidationException::withMessages(['prompt' => 'You can make '.$perPerson.' videos a day. Please come back tomorrow.']);
        }
        if ((int) Cache::get($allKey, 0) >= $everyone) {
            throw ValidationException::withMessages(['prompt' => 'The video maker is very busy today. Please try again tomorrow.']);
        }

        $length = (int) ($data['length'] ?? 30);
        try {
            $script = $writer->videoScript(['kind' => $data['kind'], 'prompt' => trim($data['prompt']), 'length' => $length]);
        } catch (TranscribeFailed $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'We could not write the video. Please try again.'], 502);
        }
        if (! empty($script['refuse'])) {
            throw ValidationException::withMessages(['prompt' => $script['refuse']]);
        }

        $scenes = array_map(fn ($s) => ['text' => $s['text'], 'search' => $s['search'], 'by' => null], $script['scenes']);

        // Bible words always come from our King James text, never from the AI.
        if ($data['kind'] === 'scripture') {
            $found = $script['reference'] !== '' ? Bible::lookup($script['reference']) : null;
            if (! is_array($found) || trim((string) ($found['text'] ?? '')) === '') {
                throw ValidationException::withMessages(['prompt' => 'We could not find a Bible verse for that. Name the verse you want, for example John 3:16, and try again.']);
            }
            array_unshift($scenes, ['text' => '“'.trim((string) $found['text']).'”', 'search' => 'sunrise sky clouds', 'by' => trim((string) $found['label']).' (KJV)']);
        }

        // The closing card takes three seconds; the scenes share the rest.
        $each = max(3.0, round(($length - 3) / max(1, count($scenes)), 1));
        $scenes = array_map(fn ($s) => $s + ['seconds' => $each], $scenes);

        Cache::add($mineKey, 0, now()->addDay());
        Cache::increment($mineKey);
        Cache::add($allKey, 0, now()->addDay());
        Cache::increment($allKey);

        return response()->json(['data' => ['title' => $script['title'], 'scenes' => $scenes, 'end' => $script['end']]]);
    }

    public function clips(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:60'],
            'page' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);

        $key = config('pixabay.key');
        if (! is_string($key) || $key === '') {
            return response()->json(['message' => 'Stock clips are not switched on yet.', 'enabled' => false], 503);
        }

        $page = (int) ($data['page'] ?? 1);
        $params = ['safesearch' => 'true', 'per_page' => self::CLIPS_PER_PAGE, 'page' => $page];
        $q = trim((string) ($data['q'] ?? ''));
        if ($q !== '') {
            $params['q'] = $q;
        }

        $body = $this->fetch($key, $params);
        if (! is_array($body)) {
            return response()->json(['message' => 'We could not reach the clip library. Please try again.'], 502);
        }

        $clips = [];
        foreach ((array) ($body['hits'] ?? []) as $h) {
            if (! is_array($h)) {
                continue;
            }
            $file = $h['videos']['medium'] ?? $h['videos']['small'] ?? $h['videos']['tiny'] ?? null;
            $thumb = $h['videos']['medium']['thumbnail'] ?? $h['videos']['small']['thumbnail'] ?? $h['videos']['tiny']['thumbnail'] ?? null;
            if (! is_array($file) || empty($file['url']) || ! $thumb) {
                continue;
            }
            $clips[] = [
                'id' => $h['id'],
                'thumb' => $thumb,
                'url' => $file['url'],
                'width' => $file['width'] ?? null,
                'height' => $file['height'] ?? null,
                'duration' => (int) ($h['duration'] ?? 0),
                'alt' => (string) ($h['tags'] ?? ''),
                'photographer' => (string) ($h['user'] ?? ''),
                'page_url' => $h['pageURL'] ?? null,
            ];
        }

        return response()->json(['data' => $clips, 'page' => $page, 'has_more' => (int) ($body['totalHits'] ?? 0) > $page * self::CLIPS_PER_PAGE, 'enabled' => true]);
    }

    /** One call to Pixabay's video search, kept for 24 hours as their rules ask. Failures are not kept. */
    private function fetch(string $key, array $params): ?array
    {
        $cacheKey = 'pixabayvideo:'.md5(json_encode($params));
        $hit = Cache::get($cacheKey);
        if (is_array($hit)) {
            return $hit;
        }

        try {
            $response = Http::timeout(10)->acceptJson()->get(rtrim((string) config('pixabay.base_url'), '/').'/videos/', ['key' => $key] + $params);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
        $body = $response->successful() ? $response->json() : null;
        if (is_array($body)) {
            Cache::put($cacheKey, $body, now()->addDay());
        }

        return is_array($body) ? $body : null;
    }
}
