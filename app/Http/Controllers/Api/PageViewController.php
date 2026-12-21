<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PageView;
use App\Support\PageViews;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;

/** Records one visit. Always answers quickly with nothing, and never gets in the way of the page. */
class PageViewController extends Controller
{
    /** POST /api/track */
    public function store(Request $request): Response
    {
        $d = $request->validate([
            'host' => ['required', Rule::in(['main', 'studio'])],
            'path' => ['required', 'string', 'max:300'],
            'visitor' => ['required', 'regex:/^[a-f0-9]{8,32}$/'],
            'referrer' => ['nullable', 'string', 'max:400'],
            'width' => ['nullable', 'integer', 'min:100', 'max:10000'],
            'country' => ['nullable', 'regex:/^[A-Za-z]{2}$/'],
        ]);

        $path = PageViews::normalise($d['path']);
        if (PageViews::ignored($path)) {
            return response()->noContent();
        }

        // A browser that sends far too many visits is dropped, and so is a flood from everyone at once.
        $mine = 'track:'.$d['visitor'];
        if (RateLimiter::tooManyAttempts($mine, 60) || RateLimiter::tooManyAttempts('track:all', 1500)) {
            return response()->noContent();
        }
        RateLimiter::hit($mine, 60);
        RateLimiter::hit('track:all', 60);

        PageView::query()->create([
            'viewed_at' => now(),
            'host' => $d['host'],
            'path' => $path,
            'section' => PageViews::section($d['host'], $path),
            'visitor_id' => $d['visitor'],
            'user_id' => $request->user('sanctum')?->getKey(),
            'referrer' => PageViews::referrerHost($d['referrer'] ?? null),
            'device' => PageViews::device(isset($d['width']) ? (int) $d['width'] : null),
            'country' => isset($d['country']) ? strtoupper($d['country']) : null,
        ]);

        // Old visits are cleared now and then, so the table stays small: nothing older than 180 days is kept.
        if (random_int(1, 2000) === 1) {
            PageView::query()->where('viewed_at', '<', now()->subDays(180))->delete();
        }

        return response()->noContent();
    }
}
