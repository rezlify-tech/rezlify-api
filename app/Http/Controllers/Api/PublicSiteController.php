<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\SiteOldName;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/sites/{name}   the published website for name.rezlify.com (or their own domain, by name)
 * Only what the owner published; never the draft. A switched-off or unpublished site is "not found".
 */
class PublicSiteController extends Controller
{
    public function show(string $name): JsonResponse
    {
        // A website whose paid time ran out says so (410), so the page can say "paused" instead of "not found".
        $paused = Site::query()->where('name', $name)->whereNotNull('published')->whereNotNull('suspended_at')->where('suspended_reason', 'expired')->first();
        if ($paused) {
            return response()->json(['paused' => true, 'name' => $paused->name, 'title' => $paused->title], 410)->header('Cache-Control', 'public, max-age=60');
        }

        $site = Site::query()
            ->where('name', $name)
            ->whereNotNull('published')
            ->whereNull('suspended_at')
            ->first();

        if (! $site) {
            // An address the website used to have: say where it went, so the visitor can be sent there.
            $moved = SiteOldName::query()->with('site')->where('name', $name)->first()?->site;
            abort_unless($moved?->name && $moved->published, 404);

            return response()->json(['moved' => $moved->name, 'message' => 'This website has a new address.'], 404)->header('Cache-Control', 'public, max-age=60');
        }

        return response()->json(['data' => ['name' => $site->name] + $site->published])
            ->header('Cache-Control', 'public, max-age=60');
    }
}
