<?php

namespace App\Services\Artisans;

use App\Models\ArtisanAward;
use App\Models\City;
use App\Models\Shop;
use App\Models\State;
use App\Support\AppSettings;
use App\Support\Emails;
use App\Support\Trades;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Locks in the winners when a month or year ends: the No. 1 artisan for each trade in each town,
 * each state and all of Nigeria (see Rankings for how stars are counted and ties broken).
 * A winner needs at least `award_min_stars` stars that month (4 times as many for a year), so a
 * single star in a quiet town doesn't make a winner.
 *
 * Safe to run again: a winner already recorded for a trade, place and period is kept, and
 * nobody is emailed twice.
 */
class Awards
{
    /** Last month and, in January, last year. */
    public static function due(): array
    {
        $now = CarbonImmutable::now('Africa/Lagos');
        $periods = [['month', $now->subMonthNoOverflow()->format('Y-m')]];
        if ($now->month === 1) {
            $periods[] = ['year', (string) ($now->year - 1)];
        }

        return $periods;
    }

    /** A finished month ("2026-10") or year ("2025"); null if it isn't over yet or isn't valid. */
    public static function finished(string $value): ?array
    {
        $now = CarbonImmutable::now('Africa/Lagos');
        if (preg_match('/^(20\d\d)-(0[1-9]|1[0-2])$/', $value)) {
            return $value < $now->format('Y-m') ? ['month', $value] : null;
        }
        if (preg_match('/^20\d\d$/', $value)) {
            return (int) $value < $now->year ? ['year', $value] : null;
        }

        return null;
    }

    /** Record the winners for a finished period. Returns the new awards. */
    public function decide(array $period): Collection
    {
        [$kind, $value] = $period;
        $min = (int) AppSettings::get('award_min_stars') * ($kind === 'year' ? 4 : 1);

        $rows = DB::table('artisan_stars')
            ->join('shops', 'shops.id', '=', 'artisan_stars.shop_id')
            ->where("artisan_stars.{$kind}", $kind === 'year' ? (int) $value : $value)
            ->whereIn('artisan_stars.shop_id', Shop::query()->live()->offersServices()->select('id'))
            ->groupBy('artisan_stars.trade', 'artisan_stars.shop_id', 'shops.city_id', 'shops.state_id')
            ->selectRaw('artisan_stars.trade AS trade, artisan_stars.shop_id AS shop_id, shops.city_id AS city_id, shops.state_id AS state_id, COUNT(*) AS stars, MAX(artisan_stars.created_at) AS reached_at')
            ->get()
            ->map(fn ($r) => [
                'trade' => $r->trade,
                'shop_id' => (int) $r->shop_id,
                'city_id' => $r->city_id !== null ? (int) $r->city_id : null,
                'state_id' => $r->state_id !== null ? (int) $r->state_id : null,
                'stars' => (int) $r->stars,
                'reached_at' => (string) $r->reached_at,
            ])
            ->filter(fn ($r) => $r['stars'] >= $min && Trades::find($r['trade']) !== null);

        $cities = City::whereIn('id', $rows->pluck('city_id')->filter()->unique())->pluck('name', 'id');
        $states = State::whereIn('id', $rows->pluck('state_id')->filter()->unique())->pluck('name', 'id');

        $created = collect();
        foreach ($rows->groupBy('trade') as $trade => $forTrade) {
            $places = [['nigeria', 'ng', 'Nigeria', $forTrade]];
            foreach ($forTrade->whereNotNull('state_id')->groupBy('state_id') as $id => $group) {
                $places[] = ['state', "state:{$id}", $states[$id] ?? null, $group];
            }
            foreach ($forTrade->whereNotNull('city_id')->groupBy('city_id') as $id => $group) {
                $places[] = ['town', "town:{$id}", $cities[$id] ?? null, $group];
            }

            foreach ($places as [$level, $key, $name, $group]) {
                if ($name === null) {
                    continue;
                }
                // Most stars; on a tie, whoever got there first.
                $best = $group->sort(fn ($a, $b) => [$b['stars'], $a['reached_at'], $a['shop_id']] <=> [$a['stars'], $b['reached_at'], $b['shop_id']])->first();

                $award = ArtisanAward::firstOrCreate(
                    ['trade' => $trade, 'place_key' => $key, 'period' => $value, 'rank' => 1],
                    ['shop_id' => $best['shop_id'], 'level' => $level, 'place_name' => $name, 'period_kind' => $kind, 'stars' => $best['stars']],
                );
                if ($award->wasRecentlyCreated) {
                    $created->push($award);
                }
            }
        }

        if ($created->isNotEmpty()) {
            $shops = Shop::with('user')->whereIn('id', $created->pluck('shop_id')->unique())->get()->keyBy('id');
            foreach ($created->groupBy('shop_id') as $shopId => $won) {
                Emails::artisanWon($shops[$shopId], $won->sortBy(fn ($a) => array_search($a->level, ['nigeria', 'state', 'town'], true))->values());
            }
            Emails::awardsDecided($created->count(), $created->first()->periodLabel());
        }

        return $created;
    }

    /**
     * For a business page: its wins, biggest first (Nigeria, then state, then town; newest first).
     *
     * @return list<array{title: string, level: string, periodKind: string, period: string}>
     */
    public static function forShop(Shop $shop, int $limit = 6): array
    {
        return ArtisanAward::where('shop_id', $shop->id)
            ->orderByDesc('period')
            ->limit(30)
            ->get()
            ->sortBy(fn (ArtisanAward $a) => [$a->period_kind === 'year' ? 0 : 1, array_search($a->level, ['nigeria', 'state', 'town'], true), -strtotime(strlen($a->period) === 4 ? $a->period.'-12-31' : $a->period.'-01')])
            ->take($limit)
            ->map(fn (ArtisanAward $a) => [
                'title' => $a->title(),
                'level' => $a->level,
                'periodKind' => $a->period_kind,
                'period' => $a->period,
            ])
            ->values()
            ->all();
    }
}
