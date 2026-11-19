<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Ai\ArtisanMatcher;
use App\Support\ClientIp;
use App\Support\Trades;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * POST /api/artisans/match { text }
 * "Describe your problem": the trades that fit what the customer typed, and a clear request to
 * send. Open to guests. AI has a daily limit per person and for the whole site; past it (or with
 * AI off) the everyday-words match still works.
 */
class ArtisanMatchController extends Controller
{
    public function __invoke(Request $request, ArtisanMatcher $matcher): JsonResponse
    {
        $data = $request->validate(
            ['text' => ['required', 'string', 'min:4', 'max:600']],
            ['text.required' => 'Tell us what you need done.', 'text.min' => 'Tell us a little more about what you need.'],
        );

        $who = $request->user('sanctum')?->id ?? 'ip:'.ClientIp::from($request);
        $perPerson = (int) config('rezlify.ai.artisan_matches_per_day', 30);
        $siteWide = (int) config('rezlify.ai.artisan_matches_per_day_total', 2000);
        $aiAllowed = ! RateLimiter::tooManyAttempts("artisan-match:{$who}", $perPerson)
            && ! RateLimiter::tooManyAttempts('artisan-match:all', $siteWide);

        if ($aiAllowed) {
            RateLimiter::hit("artisan-match:{$who}", 86_400);
            RateLimiter::hit('artisan-match:all', 86_400);
            $result = $matcher->match($data['text']);
        } else {
            $result = ['trades' => ArtisanMatcher::byWords($data['text']), 'note' => null, 'via' => 'words'];
        }

        return response()->json(['data' => [
            'trades' => collect($result['trades'])->map(function (array $t) {
                $trade = Trades::find($t['slug']);

                return [
                    'slug' => $trade['slug'],
                    'name' => $trade['name'],
                    'group' => $trade['group'],
                    'groupName' => $trade['groupName'],
                    'why' => $t['why'],
                ];
            })->values(),
            'note' => $result['note'],
            'via' => $result['via'],
        ]]);
    }
}
