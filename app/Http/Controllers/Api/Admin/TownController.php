<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\Listing;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Staff: towns people added with "My town isn't listed".
 *   GET    /api/admin/towns?status=pending|added&q=   pending = waiting; added = approved ones people added
 *   POST   /api/admin/towns/{id}/approve  { name? }   show it for everyone (optionally fix the spelling)
 *   POST   /api/admin/towns/{id}/merge    { into }    it's really another town (slug, same state):
 *                                                     ads, people and businesses move there, this one goes
 *   DELETE /api/admin/towns/{id}                      only when nothing uses it
 *
 * Merging keeps rankings in one place, so "Akure" and "Akure Town" don't split.
 */
class TownController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $status = $request->query('status', 'pending') === 'added' ? 'added' : 'pending';
        $term = trim((string) $request->query('q', ''));

        $page = City::query()
            ->with(['state:id,name,slug', 'addedBy:id,name,email'])
            ->when($status === 'pending', fn ($q) => $q->where('status', City::PENDING))
            ->when($status === 'added', fn ($q) => $q->where('status', City::APPROVED)->whereNotNull('added_by'))
            ->when($term !== '', fn ($q) => $q->where('name', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%'))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(30);

        $towns = collect($page->items());
        $uses = $this->uses($towns->pluck('id'));
        $nearby = $status === 'pending' ? $this->approvedTowns($towns->pluck('state_id')->unique()) : collect();

        return response()->json([
            'data' => $towns->map(fn (City $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'slug' => $t->slug,
                'status' => $t->status,
                'state' => ['name' => $t->state->name, 'slug' => $t->state->slug],
                'addedBy' => $t->addedBy ? ['id' => $t->addedBy->id, 'name' => $t->addedBy->name, 'email' => $t->addedBy->email] : null,
                'addedAt' => $t->created_at?->toIso8601String(),
                'uses' => $uses[$t->id] ?? ['ads' => 0, 'people' => 0, 'businesses' => 0],
                'similar' => $t->isPending() ? $this->similar($t, $nearby->get($t->state_id, collect())) : [],
            ])->values(),
            'meta' => [
                'page' => $page->currentPage(),
                'lastPage' => $page->lastPage(),
                'counts' => [
                    'pending' => City::where('status', City::PENDING)->count(),
                    'added' => City::where('status', City::APPROVED)->whereNotNull('added_by')->count(),
                ],
            ],
        ]);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $town = City::findOrFail($id);
        abort_unless($town->isPending(), 409, 'This town is already approved.');

        $data = $request->validate([
            'name' => ['nullable', 'string', 'min:2', 'max:50', "regex:/^\\p{L}[\\p{L}\\s.'\\-]*$/u"],
        ], ['name.regex' => 'Use letters only, e.g. Akungba-Akoko.']);

        if (! empty($data['name'])) {
            $name = City::tidyName($data['name']);
            $slug = City::slugFor($name);
            $clash = City::where('state_id', $town->state_id)->where('slug', $slug)->whereKeyNot($town->id)->first();
            abort_if($clash, 422, "{$clash?->name} is already on the list. Merge into it instead.");
            $town->fill(['name' => $name, 'slug' => $slug]);
        }

        $town->status = City::APPROVED;
        $town->save();
        Cache::forget('catalog:locations:v3');

        return response()->json(['message' => "{$town->name} now shows for everyone."]);
    }

    public function merge(Request $request, int $id): JsonResponse
    {
        $town = City::findOrFail($id);
        $data = $request->validate(['into' => ['required', 'string', 'max:80']]);

        $into = City::approved()
            ->where('state_id', $town->state_id)
            ->where('slug', $data['into'])
            ->whereKeyNot($town->id)
            ->first();
        abort_unless($into, 422, 'Choose an approved town in the same state.');

        DB::transaction(function () use ($town, $into) {
            Listing::where('city_id', $town->id)->update(['city_id' => $into->id]);
            User::where('city_id', $town->id)->update(['city_id' => $into->id]);
            Shop::where('city_id', $town->id)->update(['city_id' => $into->id]);
            $town->delete();
        });
        Cache::forget('catalog:locations:v3');

        return response()->json(['message' => "{$town->name} was merged into {$into->name}."]);
    }

    public function destroy(int $id): JsonResponse
    {
        $town = City::findOrFail($id);
        $uses = $this->uses(collect([$town->id]))[$town->id] ?? ['ads' => 0, 'people' => 0, 'businesses' => 0];
        abort_if(array_sum($uses) > 0, 409, 'Ads, profiles or businesses use this town. Merge it into the right town instead.');

        $town->delete();
        Cache::forget('catalog:locations:v3');

        return response()->json(['message' => "{$town->name} was removed."]);
    }

    /** @return array<int, array{ads:int, people:int, businesses:int}> */
    private function uses(Collection $ids): array
    {
        if ($ids->isEmpty()) {
            return [];
        }
        $count = fn (string $model) => $model::query()->whereIn('city_id', $ids)
            ->selectRaw('city_id, count(*) as total')->groupBy('city_id')->pluck('total', 'city_id');

        [$ads, $people, $businesses] = [$count(Listing::class), $count(User::class), $count(Shop::class)];

        return $ids->mapWithKeys(fn ($id) => [$id => [
            'ads' => (int) ($ads[$id] ?? 0),
            'people' => (int) ($people[$id] ?? 0),
            'businesses' => (int) ($businesses[$id] ?? 0),
        ]])->all();
    }

    /** Approved towns in these states, grouped by state. */
    private function approvedTowns(Collection $stateIds): Collection
    {
        return City::approved()->whereIn('state_id', $stateIds)->get(['id', 'state_id', 'name', 'slug'])->groupBy('state_id');
    }

    /**
     * Approved towns in the same state that look like the same place (spelling slips,
     * "Akure Town" vs "Akure"), best match first, so staff can merge in one click.
     */
    private function similar(City $town, Collection $candidates): array
    {
        $a = str_replace('-', '', $town->slug);

        return $candidates
            ->map(function (City $c) use ($a) {
                $b = str_replace('-', '', $c->slug);
                similar_text($a, $b, $percent);
                $contains = min(strlen($a), strlen($b)) >= 4 && (str_contains($a, $b) || str_contains($b, $a));
                $close = levenshtein($a, $b) <= 2;

                return ['town' => $c, 'score' => $contains || $close ? 100 + $percent : $percent];
            })
            ->filter(fn ($m) => $m['score'] >= 80)
            ->sortByDesc('score')
            ->take(3)
            ->map(fn ($m) => ['name' => $m['town']->name, 'slug' => $m['town']->slug])
            ->values()
            ->all();
    }
}
