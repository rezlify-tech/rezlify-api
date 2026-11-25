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
use Illuminate\Validation\Rule;
use Throwable;

/**
 * POST /api/me/site/write { answers: { different, customers, tone }, parts?: [...], services?: [titles] }
 * Drafts the website's words with AI. Nothing is saved: the owner previews and picks what to use.
 */
class SiteWriteController extends Controller
{
    public function __invoke(Request $request, SiteWriter $writer): JsonResponse
    {
        if (! AiClient::enabled()) {
            abort(503, "Writing with AI isn't available right now. You can type your own words on the page.");
        }

        $shop = Shop::query()->where('user_id', $request->user()->id)->with(['city', 'state'])->first();
        abort_unless($shop, 404, 'Set up your business page first.');
        abort_unless($shop->site()->exists(), 404, 'Start your website first.');

        $data = $request->validate([
            'answers' => ['sometimes', 'array'],
            'answers.different' => ['nullable', 'string', 'max:300'],
            'answers.customers' => ['nullable', 'string', 'max:200'],
            'answers.tone' => ['nullable', 'string', Rule::in(SiteWriter::TONES)],
            'parts' => ['sometimes', 'array', 'max:'.count(SiteWriter::PARTS)],
            'parts.*' => ['string', Rule::in(SiteWriter::PARTS)],
            'services' => ['sometimes', 'array', 'max:24'],
            'services.*' => ['nullable', 'string', 'max:80'],
        ], [
            'answers.different.max' => 'Keep "what makes you different" under 300 characters.',
            'answers.customers.max' => 'Keep "who your customers are" under 200 characters.',
        ]);

        $key = 'ai-site-write:'.$request->user()->id;
        $perDay = (int) config('rezlify.ai.site_writes_per_day', 15);
        if (RateLimiter::tooManyAttempts($key, $perDay)) {
            abort(429, "You've used Write with AI a lot today. Please try again tomorrow, or edit the words yourself.");
        }
        RateLimiter::hit($key, 86_400);

        try {
            $draft = $writer->write($shop, $data['answers'] ?? [], $data['parts'] ?? [], $data['services'] ?? []);
        } catch (Throwable $e) {
            if (! $e instanceof AiUnavailable) {
                report($e);
            }
            abort(503, "We couldn't write your website right now. Please try again in a moment.");
        }

        if (! $draft) {
            return response()->json(['message' => "We couldn't write this one. Add a little more about your business and try again."], 422);
        }

        return response()->json([
            'data' => $draft,
            'left' => max(0, $perDay - RateLimiter::attempts($key)),
        ]);
    }
}
