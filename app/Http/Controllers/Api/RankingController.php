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
use Illuminate\Validation\Rule;

/**
 * GET /api/rankings?trade=barber&level=town|state|nigeria&state=ondo&city=akure&period=2026-11|2026|month|year
 *
 * The top artisans for a trade by stars (paid jobs customers were happy with). Public.
 * Town needs state and city; state needs state. Period defaults to this month.
 */
class RankingController extends Controller
{
    private const LIMIT = 50;

    public function index(Request $request, Rankings $rankings): JsonResponse
    {
        $data = $request->validate([
            'trade' => ['required', 'string', Rule::in(Trades::slugs())],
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

        $trade = Trades::find($data['trade']);
        $placeId = match ($level) {
            'town' => $city->id,
            'state' => $state->id,
            default => null,
        };
        $order = $rankings->order($trade['slug'], $level, $placeId, $period);
        $top = $order->take(self::LIMIT)->values();

        $shops = Shop::query()
            ->with(['photos', 'city', 'state', 'user'])
            ->whereIn('id', $top->pluck('shop_id'))
            ->get()
            ->keyBy('id');

        return response()->json([
            'data' => $top->map(function (array $row, int $i) use ($shops) {
                $s = $shops->get($row['shop_id']);
                if (! $s) {
                    return null;
                }
                $cover = $s->photos->firstWhere('is_cover', true) ?? $s->photos->first();

                return [
                    'rank' => $i + 1,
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
            })->filter()->values(),
            'meta' => [
                'trade' => ['slug' => $trade['slug'], 'name' => $trade['name']],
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
                'total' => $order->count(),
            ],
        ]);
    }
}
