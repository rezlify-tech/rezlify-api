<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\SitePreview;
use App\Models\SiteProduct;
use App\Support\OwnerSite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Sharing a website that is still being built, for a short time.
 *
 *   GET    /api/me/site/preview-link   the link that works now, or data: null
 *   POST   /api/me/site/preview-link   { minutes?: 5..60 }   makes a link (replacing any older one); 60 is the most
 *   DELETE /api/me/site/preview-link   stops sharing
 *   GET    /api/previews/{token}       what anyone with the link sees: the draft as it is now, until the link expires
 */
class SitePreviewController extends Controller
{
    public function current(Request $request): JsonResponse
    {
        $site = OwnerSite::resolve($request);
        $link = $site->previews()->where('expires_at', '>', now())->latest('expires_at')->first();

        return response()->json(['data' => $link?->present()]);
    }

    public function store(Request $request): JsonResponse
    {
        $site = OwnerSite::resolve($request);
        $data = $request->validate(['minutes' => ['nullable', 'integer', 'min:5', 'max:'.SitePreview::MAX_MINUTES]]);

        // One link at a time: the new one replaces the old, and finished ones are cleared away.
        $site->previews()->delete();
        $link = $site->previews()->create([
            'token' => Str::random(40),
            'expires_at' => now()->addMinutes((int) ($data['minutes'] ?? SitePreview::MAX_MINUTES)),
        ]);

        return response()->json(['data' => $link->present()], 201);
    }

    public function destroy(Request $request): JsonResponse
    {
        OwnerSite::resolve($request)->previews()->delete();

        return response()->json(['data' => null]);
    }

    public function show(string $token): JsonResponse
    {
        $link = SitePreview::query()->where('token', $token)->where('expires_at', '>', now())->with('site')->first();
        $site = $link?->site;
        abort_if(! $site || $site->suspended_at, 404);

        return response()->json(['data' => $this->draft($site) + ['expires_at' => $link->expires_at->toIso8601String()]])
            ->header('Cache-Control', 'no-store');
    }

    private function draft(Site $site): array
    {
        return ['name' => $site->name] + $site->snapshot() + [
            'products' => $site->products()->where('is_visible', true)->get()->map(fn (SiteProduct $product) => $product->present())->values()->all(),
        ];
    }
}
