<?php

namespace App\Support;

use App\Models\PageView;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** The numbers behind the admin's Visitors block: totals for a period and the one before, what people use most, where they come from. Lagos time. */
class AnalyticsReport
{
    private const DAYS = 30;

    /** The day a visit happened in Lagos (always one hour ahead of UTC), written for whichever database is in use. */
    private static function localDay(): string
    {
        return match (DB::connection()->getDriverName()) {
            'pgsql' => "((viewed_at AT TIME ZONE 'UTC') AT TIME ZONE 'Africa/Lagos')::date",
            'sqlite' => "date(viewed_at, '+1 hour')",
            default => 'date(viewed_at + interval 1 hour)',
        };
    }

    /** @return array{from: CarbonImmutable, prevFrom: CarbonImmutable, prevTo: CarbonImmutable} */
    public static function window(string $period, CarbonImmutable $now): array
    {
        [$from, $prevFrom, $prevTo] = match ($period) {
            'today' => [$now->startOfDay(), $now->startOfDay()->subDay(), $now->subDay()],
            'month' => [$now->subDays(30), $now->subDays(60), $now->subDays(30)],
            default => [$now->subDays(7), $now->subDays(14), $now->subDays(7)],
        };

        return ['from' => $from, 'prevFrom' => $prevFrom, 'prevTo' => $prevTo];
    }

    /** @return array<string, mixed> */
    public static function build(string $period, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('Africa/Lagos');
        $w = self::window($period, $now);
        $in = fn (CarbonImmutable $a, CarbonImmutable $b) => PageView::query()->whereBetween('viewed_at', [$a->utc(), $b->utc()]);

        $totals = function (CarbonImmutable $a, CarbonImmutable $b) use ($in): array {
            $r = $in($a, $b)->selectRaw('count(*) as views, count(distinct visitor_id) as visitors, count(distinct case when user_id is not null then visitor_id end) as signed')->first();

            return ['views' => (int) $r->views, 'visitors' => (int) $r->visitors, 'signedIn' => (int) $r->signed];
        };

        $groups = fn (string $column, ?string $host = null, int $limit = 10) => $in($w['from'], $now)
            ->when($host, fn ($q) => $q->where('host', $host))
            ->selectRaw("coalesce($column, '') as name, count(*) as views, count(distinct visitor_id) as visitors")
            ->groupBy(DB::raw("coalesce($column, '')"))
            ->orderByDesc('visitors')->orderByDesc('views')
            ->limit($limit)->get()
            ->map(fn ($r) => ['name' => (string) $r->name, 'views' => (int) $r->views, 'visitors' => (int) $r->visitors])->all();

        $pages = $in($w['from'], $now)
            ->selectRaw('host, path, count(*) as views, count(distinct visitor_id) as visitors')
            ->groupBy('host', 'path')->orderByDesc('views')->limit(15)->get()
            ->map(fn ($r) => ['host' => $r->host, 'path' => $r->path, 'views' => (int) $r->views, 'visitors' => (int) $r->visitors])->all();

        $local = self::localDay();
        $since = $now->startOfDay()->subDays(self::DAYS - 1);
        $daily = PageView::query()->where('viewed_at', '>=', $since->utc())
            ->selectRaw("$local as day, count(*) as views, count(distinct visitor_id) as visitors")
            ->groupBy(DB::raw($local))->get()->keyBy(fn ($r) => (string) substr((string) $r->day, 0, 10));
        $series = [];
        for ($i = 0; $i < self::DAYS; $i++) {
            $d = $since->addDays($i)->format('Y-m-d');
            $series[] = ['date' => $d, 'views' => (int) ($daily[$d]->views ?? 0), 'visitors' => (int) ($daily[$d]->visitors ?? 0)];
        }

        return [
            'period' => $period,
            'current' => $totals($w['from'], $now),
            'previous' => $totals($w['prevFrom'], $w['prevTo']),
            'live' => (int) PageView::query()->where('viewed_at', '>=', $now->subMinutes(5)->utc())->distinct()->count('visitor_id'),
            'hosts' => $groups('host', null, 2),
            'studioFeatures' => $groups('section', 'studio', 12),
            'mainSections' => $groups('section', 'main', 8),
            'pages' => $pages,
            'referrers' => $groups('referrer', null, 8),
            'devices' => $groups('device', null, 4),
            'countries' => $groups('country', null, 8),
            'series' => $series,
        ];
    }
}
