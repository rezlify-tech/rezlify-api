<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Services\Ai\AiClient;
use App\Services\Ai\AiUnavailable;
use App\Services\Ai\SiteWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * POST /api/me/site/ai-fill { description, section_id? }
 * Writes the owner's website words from a short description of the business. Only the [bracketed] starter
 * words are replaced; what the owner already wrote stays. Nothing is published.
 */
class SiteAiController extends Controller
{
    public function fill(Request $request, SiteWriter $writer): JsonResponse
    {
        $site = \App\Support\OwnerSite::resolve($request);

        if (! \App\Services\Ai\SiteArchitect::available()) {
            abort(503, "Filling in with AI isn't available right now. You can write the words yourself.");
        }

        $data = $request->validate(
            [
                'description' => ['required', 'string', 'min:15', 'max:800'],
                'section_id' => ['sometimes', 'nullable', 'integer'],
            ],
            ['description.required' => 'Tell us about your business first.', 'description.min' => 'Tell us a little more about your business.'],
        );
        $sectionId = isset($data['section_id']) ? (int) $data['section_id'] : null;
        if ($sectionId) {
            abort_unless($site->sections()->where('site_sections.id', $sectionId)->exists(), 404, 'That part is not on your website.');
        }

        if ($writer->countRemaining($site) === 0) {
            return response()->json(['data' => $site->fresh()->present(), 'filled' => 0, 'remaining' => 0, 'message' => 'Every part already has your words.']);
        }

        $key = 'site-fill:'.$request->user()->id;
        $limit = (int) config('rezlify.ai.site_fills_per_day', 6);
        \App\Support\AiAllowance::gate($request->user()->id, 'site_fill', $key, $limit, "You've used AI fill a lot today. Please try again tomorrow, or write the words yourself.");
        $paid = \App\Support\AiAllowance::count($request->user()->id, 'site_fill', $key, $limit);

        try {
            $result = $writer->fill($site, $data['description'], $sectionId);
        } catch (Throwable $e) {
            if ($paid) {
                \App\Support\AiAllowance::giveBack($request->user()->id, 'site_fill');
            }
            \Illuminate\Support\Facades\Log::warning('Fill with AI failed: '.\Illuminate\Support\Str::limit($e->getMessage(), 300));
            if (! $e instanceof AiUnavailable) {
                report($e);
            }
            abort(503, "We couldn't fill in your website right now. Please try again in a moment.");
        }

        $message = $result['filled'] > 0
            ? "Done. We wrote {$result['filled']} parts. Check them and change anything you like."
            : 'We needed a bit more about your business to write anything. Add more detail and try again.';

        return response()->json(['data' => $site->fresh()->present()] + $result + ['message' => $message]);
    }
}
