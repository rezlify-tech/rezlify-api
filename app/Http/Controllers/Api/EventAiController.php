<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Ai\AiUnavailable;
use App\Services\Ai\EventWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/** POST /api/me/event-ai-fill { kind, words?, flyer? } : a draft for a new event or form. Nothing is saved. */
class EventAiController extends Controller
{
    public function fill(Request $request, EventWriter $writer): JsonResponse
    {
        if (! EventWriter::available()) {
            abort(503, "Filling with AI isn't available right now. You can fill it in yourself.");
        }

        $data = $request->validate(
            [
                'kind' => ['required', 'in:event,form'],
                'words' => ['nullable', 'required_without:flyer', 'string', 'min:8', 'max:800'],
                'flyer' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
            ],
            [
                'words.required_without' => 'Add your flyer, or tell us what it is about.',
                'words.min' => 'Tell us a little more.',
            ],
        );

        $limit = (int) config('rezlify.ai.event_fills_per_day', 5);
        $key = 'event-fill:'.$request->user()->id;
        \App\Support\AiAllowance::gate($request->user()->id, 'event_fill', $key, $limit, "You've used your {$limit} AI fills for today. Try again tomorrow, or fill it in yourself.");

        try {
            $result = $writer->draft($data['kind'], trim((string) ($data['words'] ?? '')), $request->file('flyer'));
        } catch (Throwable $e) {
            if (! $e instanceof AiUnavailable) {
                report($e);
            }
            abort(503, "We couldn't fill it in right now. Please try again in a moment.");
        }

        // Only an answer we can use counts towards the day's limit.
        abort_if($result === null, 422, "We couldn't read enough from that. Use a clearer flyer or add more words.");
        \App\Support\AiAllowance::count($request->user()->id, 'event_fill', $key, $limit);

        return response()->json($result + ['remaining' => RateLimiter::remaining($key, $limit) + \App\Support\AiAllowance::left($request->user()->id, 'event_fill')]);
    }
}
