<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Ai\AiClient;
use App\Services\Ai\PhotoSearch;
use App\Services\Listings\ListingSearch;
use App\Support\ClientIp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * POST /api/search/photo  multipart { photo }
 * Search with a photo. Returns what to search for (the website then runs a normal search).
 * Open to guests too, with a daily limit per person and for the whole site.
 */
class PhotoSearchController extends Controller
{
    public function __invoke(Request $request, PhotoSearch $search, ListingSearch $listings): JsonResponse
    {
        if (! AiClient::enabled()) {
            abort(503, "Searching with a photo isn't available right now. Try typing what you're looking for.");
        }

        $request->validate(
            ['photo' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240']],
            ['photo.required' => 'Choose a photo first.', 'photo.max' => 'That photo is too large (10MB max).'],
        );

        $who = $request->user('sanctum')?->id ?? 'ip:'.ClientIp::from($request);
        $perPerson = (int) config('rezlify.ai.photo_searches_per_day', 10);
        $siteWide = (int) config('rezlify.ai.photo_searches_per_day_total', 500);

        if (RateLimiter::tooManyAttempts("photo-search:{$who}", $perPerson)) {
            abort(429, "You've searched with photos a lot today. Try typing what you're looking for, or come back tomorrow.");
        }
        if (RateLimiter::tooManyAttempts('photo-search:all', $siteWide)) {
            abort(429, 'Photo search is very busy today. Try typing what you\'re looking for.');
        }
        RateLimiter::hit("photo-search:{$who}", 86_400);
        RateLimiter::hit('photo-search:all', 86_400);

        try {
            $result = $search->understand($request->file('photo'));
        } catch (Throwable $e) {
            if (! $e instanceof \App\Services\Ai\AiUnavailable) {
                report($e); // out of credit is logged once by AiClient, not for every request
            }
            abort(503, "We couldn't read your photo right now. Try typing what you're looking for.");
        }

        if (! $result) {
            return response()->json([
                'message' => "We couldn't tell what's in this photo. Try a clear photo of just the item.",
            ], 422);
        }

        return response()->json(['data' => $this->loosenUntilFound($result, $listings)]);
    }

    /**
     * The AI's description can be stricter than the ads are written ("watch" vs "wristwatch",
     * a seller who didn't pick a colour). Try the full search first, then looser ones, and
     * send back the first that finds something. If none do, the full one (the search page
     * then shows "You might like").
     */
    private function loosenUntilFound(array $r, ListingSearch $listings): array
    {
        $words = $r['q'];
        $firstWord = $words !== '' ? explode(' ', $words)[0] : '';

        $tries = [
            ['q' => $words, 'brand' => $r['brand'], 'specs' => $r['specs']],          // everything
            ['q' => $words, 'brand' => $r['brand'], 'specs' => []],                   // without details
            ['q' => $firstWord, 'brand' => $r['brand'], 'specs' => []],               // just the first word (often the brand)
            ['q' => '', 'brand' => $r['brand'], 'specs' => $r['specs']],              // category + details
            ['q' => '', 'brand' => null, 'specs' => array_intersect_key($r['specs'], ['type' => 1])], // category + type
        ];

        foreach ($tries as $try) {
            $filters = array_filter([
                'q' => $try['q'],
                'category' => $r['category'],
                'brand' => $try['brand'],
                'f' => $try['specs'] ?: null,
            ]);
            if ($filters && $listings->query($filters)->exists()) {
                return array_merge($r, ['q' => $try['q'], 'brand' => $try['brand'], 'specs' => $try['specs']]);
            }
        }

        // A word match anywhere on the site, even in another category.
        if ($words !== '' && $listings->query(['q' => $firstWord])->exists()) {
            return array_merge($r, ['category' => null, 'q' => $firstWord, 'brand' => null, 'specs' => []]);
        }

        return $r;
    }
}
