<?php

namespace App\Http\Controllers\Api;

use App\Enums\ListingStatus;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\State;
use App\Support\Trades;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Data the website needs to build menus, filters and the sell form.
 * Cached, because it rarely changes. Clear with: php artisan cache:clear
 */
class CatalogController extends Controller
{
    /** GET /api/catalog/categories: roots with their sub-categories, fields and live ad counts. */
    public function categories(): JsonResponse
    {
        $data = Cache::remember('catalog:categories:v3', now()->addMinutes(10), function () {
            $counts = DB::table('listings')
                ->where('status', ListingStatus::Active->value)
                ->whereNull('deleted_at')
                ->groupBy('category_id')
                // Named column: PostgreSQL calls an unnamed count(*) "count", SQLite calls it "count(*)".
                ->selectRaw('category_id, count(*) as total')
                ->pluck('total', 'category_id');

            return Category::query()
                ->roots()
                ->active()
                ->with(['children' => fn ($q) => $q->active()->with('fields')])
                ->get()
                ->map(function (Category $root) use ($counts) {
                    $children = $root->children->map(fn (Category $child) => [
                        'name' => $child->name,
                        'slug' => $child->slug,
                        'icon' => $child->icon,
                        'conditions' => $child->conditionOptions(),
                        'listingCount' => (int) ($counts[$child->id] ?? 0),
                        'fields' => $child->fields->map(fn ($f) => [
                            'key' => $f->key,
                            'label' => $f->label,
                            'type' => $f->type,
                            'options' => $f->options,
                            'showWhen' => $f->show_when,
                            'required' => $f->is_required,
                            'filterable' => $f->is_filterable,
                        ])->values(),
                    ])->values();

                    return [
                        'name' => $root->name,
                        'slug' => $root->slug,
                        'icon' => $root->icon,
                        'listingCount' => (int) ($counts[$root->id] ?? 0) + $children->sum('listingCount'),
                        'children' => $children,
                    ];
                })
                ->values()
                // Plain arrays: the cache won't store PHP objects like Collections.
                ->toArray();
        });

        return response()->json(['data' => $data]);
    }

    /** GET /api/features: which parts of the app are switched on (set by admins in Settings). */
    public function features(): JsonResponse
    {
        return response()->json([
            'verification' => \App\Support\AppSettings::verificationOpen(),
            // AI help on the sell form ("Fill in from a photo", "Improve my ad"): on once an AI key is set up.
            'photoFill' => \App\Services\Ai\ListingSuggester::enabled(),
            'aiWriting' => \App\Services\Ai\ListingSuggester::enabled(),
            'photoSearch' => \App\Services\Ai\ListingSuggester::enabled(),
            // "Fill in with AI" for a business website.
            'siteFill' => \App\Services\Ai\ListingSuggester::enabled(),
            'feed' => \App\Support\AppSettings::feedOn(),
            'loadingScreen' => \App\Support\AppSettings::loadingScreenOn(),
        ]);
    }

    /** GET /api/catalog/locations: states with their towns (approved ones only; towns people added wait for staff). */
    public function locations(): JsonResponse
    {
        $data = Cache::remember('catalog:locations:v3', now()->addDay(), fn () => State::query()
            ->with(['cities' => fn ($q) => $q->approved()->orderBy('name')])
            ->orderBy('name')
            ->get()
            ->map(fn (State $state) => [
                'name' => $state->name,
                'slug' => $state->slug,
                'cities' => $state->cities->map(fn ($c) => ['name' => $c->name, 'slug' => $c->slug])->values()->all(),
            ])
            ->values()
            ->all());

        return response()->json(['data' => $data]);
    }

    /** GET /api/catalog/trades: artisan trade groups and their trades (barber, tailor, plumber…). */
    public function trades(): JsonResponse
    {
        return response()->json(['data' => Trades::catalog(), 'modes' => Trades::MODES]);
    }
}
