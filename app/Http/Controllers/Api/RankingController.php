<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\Shop;
use App\Models\State;
use App\Services\Artisans\Rankings;
use App\Support\Trades;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * Rankings of artisans by stars (paid jobs customers were happy with). Public.
 *
 *   GET /api/rankings?trade=barber&level=town|state|nigeria&state=ondo&city=akure&period=
 *       The top 50 for one trade.
 *   GET /api/rankings/leaders?level=&state=&city=&period=
 *       The top 3 of every trade that has stars, for the "Top artisans" page.
 *
 * Town needs state and city; state needs state. Period: "2026-11", "2026", "month" (default) or "year".
 */
class RankingController extends Controller
{
    private const LIMIT = 50;

    private const PER_TRADE = 3;

    public function index(Request $request, Rankings $rankings): JsonResponse
    {
        $request->validate(['trade' => ['required', 'string', Rule::in(Trades::slugs())]]);
        [$level, $placeId, $meta, $period] = $this->where($request);

        $trade = Trades::find($request->query('trade'));
        $order = $rankings->order($trade['slug'], $level, $placeId, $period);
        $top = $order->take(self::LIMIT)->values();
        $shops = $this->shops($top->pluck('shop_id'));

        return response()->json([
            'data' => $top->map(fn (array $row, int $i) => $this->row($row, $i + 1, $shops))->filter()->values(),
            'meta' => $meta + [
                'trade' => ['slug' => $trade['slug'], 'name' => $trade['name']],
                'total' => $order->count(),
            ],
        ]);
    }

    public function leaders(Request $request, Rankings $rankings): JsonResponse
    {
        [$level, $placeId, $meta, $period] = $this->where($request);

        $leaders = $rankings->leaders($level, $placeId, $period, self::PER_TRADE);
        $shops = $this->shops(collect($leaders)->flatten(1)->pluck('shop_id')->unique());

        $data = [];
        foreach ($leaders as $slug => $rows) {
            $trade = Trades::find($slug);
            $top = collect($rows)->map(fn (array $row, int $i) => $this->row($row, $i + 1, $shops))->filter()->values();
            if ($trade && $top->isNotEmpty()) {
                $data[] = [
                    'trade' => ['slug' => $trade['slug'], 'name' => $trade['name'], 'group' => $trade['group'], 'groupName' => $trade['groupName']],
                    'top' => $top,
                ];
            }
        }

        return response()->json(['data' => $data, 'meta' => $meta]);
    }

    /**
     * The place and period asked for.
     *
     * @return array{0: string, 1: int|null, 2: array, 3: array}
     */
    private function where(Request $request): array
    {
        $data = $request->validate([
            'level' => ['nullable', Rule::in(Rankings::LEVELS)],
            'state' => ['nullable', 'string', 'max:40', 'required_if:level,town,state'],
            'city' => ['nullable', 'string', 'max:80', 'required_if:level,town'],
            'period' => ['nullable', 'string', 'max:7'],
        ], [
            'state.required_if' => 'Pick a state.',
            'city.required_if' => 'Pick a town.',
        ]);

        $period = Rankings::period($data['period'] ?? null);
        abort_if($period === null, 422, 'Pick a month or year up to now.');

        $level = $data['level'] ?? 'nigeria';
        $state = $level !== 'nigeria' ? State::where('slug', $data['state'])->first() : null;
        $city = $level === 'town' && $state ? City::approved()->where('state_id', $state->id)->where('slug', $data['city'])->first() : null;
        abort_if($level !== 'nigeria' && ! $state, 404, 'We don\'t know that state.');
        abort_if($level === 'town' && ! $city, 404, 'We don\'t know that town.');

        $placeId = match ($level) {
            'town' => $city->id,
            'state' => $state->id,
            default => null,
        };

        return [$level, $placeId, [
            'level' => $level,
            'place' => match ($level) {
                'town' => $city->name,
                'state' => $state->name,
                default => 'Nigeria',
            },
            'state' => $state?->name,
            'period' => $period[1],
            'periodKind' => $period[0],
            'periodLabel' => Rankings::periodLabel($period),
            'isCurrent' => $period === Rankings::period($period[0] === 'year' ? 'year' : null),
        ], $period];
    }

    /** @return Collection<int, Shop> keyed by id */
    private function shops(Collection $ids): Collection
    {
        return Shop::query()
            ->with(['photos', 'city', 'state', 'user'])
            ->whereIn('id', $ids->all())
            ->get()
            ->keyBy('id');
    }

    private function row(array $row, int $rank, Collection $shops): ?array
    {
        /** @var Shop|null $s */
        $s = $shops->get($row['shop_id']);
        if (! $s) {
            return null;
        }
        $cover = $s->photos->firstWhere('is_cover', true) ?? $s->photos->first();

        return [
            'rank' => $rank,
            'stars' => $row['stars'],
            'artisan' => [
                'slug' => $s->slug,
                'name' => $s->name,
                'coverUrl' => $cover?->url(),
                'city' => $s->city?->name,
                'state' => $s->state?->name,
                'isCacVerified' => $s->cac_verified_at !== null,
                'totalStars' => (int) $s->stars_count,
                'owner' => [
                    'name' => $s->user?->name,
                    'avatarUrl' => $s->user?->avatar_url,
                    'isVerified' => (bool) $s->user?->isVerified(),
                ],
            ],
        ];
    }
}
