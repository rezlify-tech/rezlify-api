<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Services\Ai\AdImprover;
use App\Services\Ai\ListingSuggester;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * AI help on the sell form. Nothing is saved; the seller always checks and decides.
 *   POST /api/listings/suggest  multipart { photos[] (1–3) }: "Fill in from a photo"
 *   POST /api/listings/improve  { category, title, description, condition, specs }: "Improve my ad"
 */
class ListingSuggestionController extends Controller
{
    public function improve(Request $request, AdImprover $improver): JsonResponse
    {
        if (! ListingSuggester::enabled()) {
            abort(503, "Improving ads isn't available right now.");
        }

        $me = $request->user();
        if (! $me->isActive()) {
            abort(403, 'Your account cannot post ads right now. Please contact support.');
        }

        $data = $request->validate([
            'category' => ['nullable', 'string', 'max:80'],
            'title' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:5000'],
            'condition' => ['nullable', 'string', 'max:40'],
            'specs' => ['nullable', 'array', 'max:20'],
            'specs.*' => ['nullable', 'string', 'max:120'],
        ], ['title.required' => 'Write a title first, then we can improve it.']);

        if (mb_strlen(trim($data['title'].' '.($data['description'] ?? ''))) < 10) {
            abort(422, 'Write a little about your item first, then we can improve it.');
        }

        $key = 'ai-improve:'.$me->id;
        $perDay = (int) config('rezlify.ai.suggestions_per_day', 20);
        \App\Support\AiAllowance::gate($me->id, 'listing_improve', $key, $perDay, "You've used Improve a lot today. Please try again tomorrow.");
        $paid = \App\Support\AiAllowance::count($me->id, 'listing_improve', $key, $perDay);

        $category = filled($data['category'] ?? null) ? Category::where('slug', $data['category'])->first() : null;
        $condition = (string) ($data['condition'] ?? '');
        $conditionLabel = $category ? ($category->conditionOptions()[$condition] ?? $condition) : $condition;

        try {
            $better = $improver->improve($category, $data['title'], (string) ($data['description'] ?? ''), $conditionLabel, array_map('strval', array_filter($data['specs'] ?? [], 'is_string')));
        } catch (Throwable $e) {
            if (! $e instanceof \App\Services\Ai\AiUnavailable) {
                report($e); // out of credit is logged once by AiClient, not for every request
            }
            // Nothing came of it (improve).
            if ($paid) {
                \App\Support\AiAllowance::giveBack($me->id, 'listing_improve');
            }
            abort(503, "We couldn't improve your ad right now. Please try again in a moment.");
        }

        if (! $better) {
            // No better ad.
            if ($paid) {
                \App\Support\AiAllowance::giveBack($me->id, 'listing_improve');
            }
            return response()->json(['message' => "We couldn't improve this one. Your ad is fine as it is."], 422);
        }

        return response()->json(['data' => $better]);
    }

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
        \App\Support\AiAllowance::gate($me->id, 'listing_photo', $key, $perDay, "You've used photo fill a lot today. Please fill in the details yourself, or try again tomorrow.");
        $paid = \App\Support\AiAllowance::count($me->id, 'listing_photo', $key, $perDay);

        try {
            $draft = $suggester->suggest($request->file('photos'));
        } catch (Throwable $e) {
            if (! $e instanceof \App\Services\Ai\AiUnavailable) {
                report($e); // out of credit is logged once by AiClient, not for every request
            }
            // Nothing came of it (photo).
            if ($paid) {
                \App\Support\AiAllowance::giveBack($me->id, 'listing_photo');
            }
            abort(503, "We couldn't read your photo right now. Please fill in the details yourself.");
        }

        if (! $draft) {
            // Nothing seen in the photo.
            if ($paid) {
                \App\Support\AiAllowance::giveBack($me->id, 'listing_photo');
            }
            return response()->json([
                'message' => "We couldn't tell what's in this photo. Try a clear photo of just the item, or fill in the details yourself.",
            ], 422);
        }

        return response()->json(['data' => $draft]);
    }
}
