<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Ai\ListingSuggester;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * POST /api/listings/suggest  multipart { photos[] (1–3) }
 * "Fill in from a photo": a draft ad for the seller to check. Nothing is saved.
 */
class ListingSuggestionController extends Controller
{
    public function __invoke(Request $request, ListingSuggester $suggester): JsonResponse
    {
        if (! ListingSuggester::enabled()) {
            abort(503, "Filling in from a photo isn't available right now. Please fill in the details yourself.");
        }

        $me = $request->user();
        if (! $me->isActive()) {
            abort(403, 'Your account cannot post ads right now. Please contact support.');
        }

        $request->validate([
            'photos' => ['required', 'array', 'min:1', 'max:3'],
            'photos.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
        ], [
            'photos.required' => 'Add a photo of your item first.',
            'photos.*.max' => 'Each photo must be 10MB or smaller.',
        ]);

        // A daily allowance per seller keeps the cost predictable.
        $key = 'ai-suggest:'.$me->id;
        $perDay = (int) config('rezlify.ai.suggestions_per_day', 20);
        if (RateLimiter::tooManyAttempts($key, $perDay)) {
            abort(429, "You've used photo fill a lot today. Please fill in the details yourself, or try again tomorrow.");
        }
        RateLimiter::hit($key, 86_400);

        try {
            $draft = $suggester->suggest($request->file('photos'));
        } catch (Throwable $e) {
            report($e);
            abort(503, "We couldn't read your photo right now. Please fill in the details yourself.");
        }

        if (! $draft) {
            return response()->json([
                'message' => "We couldn't tell what's in this photo. Try a clear photo of just the item, or fill in the details yourself.",
            ], 422);
        }

        return response()->json(['data' => $draft]);
    }
}
