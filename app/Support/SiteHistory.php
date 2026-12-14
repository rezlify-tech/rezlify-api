<?php

namespace App\Support;

use App\Models\Site;
use Illuminate\Support\Facades\DB;

/**
 * Undo and redo for the website builder. Each change to a website keeps how it was just before; undo puts that back
 * (and keeps what it replaced so redo can bring it forward). The most recent KEEP steps are kept.
 */
class SiteHistory
{
    public const KEEP = 40;

    /** Edits to the same thing made within this many seconds count as one step (typing in a box saves many times). */
    public const JOIN_SECONDS = 5;

    private const DETAILS = ['grain', 'title', 'tagline', 'logo_path', 'logo_spec', 'favicon_path', 'contact', 'footer', 'nav'];

    /** The website as it is now: its design, every page and section, and its details. The address and publishing are left alone. */
    public static function snapshot(Site $site): array
    {
        return ['design' => $site->designBackup(), 'details' => $site->only(self::DETAILS)];
    }

    /** Keeps `$before` as an undo step. Anything that could be redone is gone, as in any editor. */
    public static function remember(Site $site, array $before, string $key, bool $joinable): void
    {
        DB::table('site_history')->where('site_id', $site->id)->where('kind', 'redo')->delete();

        $latest = DB::table('site_history')->where('site_id', $site->id)->where('kind', 'undo')->orderByDesc('id')->first();
        if ($joinable && $latest && $latest->key === $key && $latest->updated_at >= now()->subSeconds(self::JOIN_SECONDS)->toDateTimeString()) {
            DB::table('site_history')->where('id', $latest->id)->update(['updated_at' => now()]);

            return;
        }

        DB::table('site_history')->insert([
            'site_id' => $site->id, 'kind' => 'undo', 'key' => $key,
            'snapshot' => json_encode($before), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $old = DB::table('site_history')->where('site_id', $site->id)->where('kind', 'undo')->orderByDesc('id')->skip(self::KEEP)->take(1000)->pluck('id');
        if ($old->isNotEmpty()) {
            DB::table('site_history')->whereIn('id', $old)->delete();
        }
    }

    /** Takes the newest step of one kind, puts the website back as it was, and keeps what it replaced as a step of the other kind. */
    public static function move(Site $site, string $from, string $to): bool
    {
        return DB::transaction(function () use ($site, $from, $to) {
            $row = DB::table('site_history')->where('site_id', $site->id)->where('kind', $from)->orderByDesc('id')->lockForUpdate()->first();
            if (! $row) {
                return false;
            }

            $current = self::snapshot($site);
            DB::table('site_history')->where('id', $row->id)->delete();
            self::restore($site, json_decode($row->snapshot, true));
            DB::table('site_history')->insert([
                'site_id' => $site->id, 'kind' => $to, 'key' => $row->key,
                'snapshot' => json_encode($current), 'created_at' => now(), 'updated_at' => now(),
            ]);

            return true;
        });
    }

    /** @return array{undo: int, redo: int} */
    public static function counts(Site $site): array
    {
        $rows = DB::table('site_history')->where('site_id', $site->id)->selectRaw('kind, count(*) as n')->groupBy('kind')->pluck('n', 'kind');

        return ['undo' => (int) ($rows['undo'] ?? 0), 'redo' => (int) ($rows['redo'] ?? 0)];
    }

    private static function restore(Site $site, array $snap): void
    {
        $design = $snap['design'];
        $site->restorePages($design['pages'] ?? []);
        $site->forceFill(array_merge(
            ['template_key' => $design['template_key'], 'mode' => $design['mode'], 'colors' => ($design['colors'] ?? []) ?: null],
            $snap['details'] ?? [],
        ))->save();
        $site->touch();
    }
}
