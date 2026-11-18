<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Ai\AiClient;
use App\Services\Ai\PhotoSearch;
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
    public function __invoke(Request $request, PhotoSearch $search): JsonResponse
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
            report($e);
            abort(503, "We couldn't read your photo right now. Try typing what you're looking for.");
        }

        if (! $result) {
            return response()->json([
                'message' => "We couldn't tell what's in this photo. Try a clear photo of just the item.",
            ], 422);
        }

        return response()->json(['data' => $result]);
    }
}
