<?php

namespace App\Console\Commands;

use App\Services\Artisans\Awards;
use Illuminate\Console\Command;

/**
 * Records last month's winners (and last year's, in January). Runs daily so a missed run
 * catches up; winners already recorded are kept and nobody is emailed twice.
 *   php artisan rankings:award                 last month (and last year in January)
 *   php artisan rankings:award --period=2026-10
 */
class AwardArtisans extends Command
{
    protected $signature = 'rankings:award {--period= : A finished month (2026-10) or year (2025)}';

    protected $description = 'Record the No. 1 artisans for each trade in each town, state and Nigeria';

    public function handle(Awards $awards): int
    {
        $asked = $this->option('period');
        if ($asked !== null) {
            $period = Awards::finished((string) $asked);
            if (! $period) {
                $this->error('Give a month or year that is already over, e.g. 2026-10 or 2025.');

                return self::FAILURE;
            }
            $periods = [$period];
        } else {
            $periods = Awards::due();
        }

        foreach ($periods as $period) {
            $new = $awards->decide($period);
            $this->info("{$period[1]}: {$new->count()} new winner(s).");
        }

        return self::SUCCESS;
    }
}
