<?php

namespace App\Console\Commands;

use App\Models\HostedSite;
use App\Services\Hosting\Hosting;
use App\Services\Hosting\Safety;
use Illuminate\Console\Command;

/** Looks through the websites that are already live. It takes nothing down: an admin decides. */
class ScanHostedSites extends Command
{
    protected $signature = 'hosting:scan';

    protected $description = 'Check live hosted websites and put the doubtful ones on the admin list';

    public function handle(): int
    {
        $looked = $found = 0;
        foreach (HostedSite::query()->whereNull('removed_at')->whereNull('taken_down_at')->cursor() as $site) {
            $folder = Hosting::folder($site).'/v'.$site->live_version;
            if (! $site->live_version || ! is_dir($folder)) {
                continue;
            }
            $looked++;
            $check = Safety::inspect($folder);
            $doubts = $check['flags'];
            if ($check['refused']) {
                array_unshift($doubts, 'Asks for '.implode(', ', $check['refused']).'.');
            }
            if (! $doubts) {
                continue;
            }
            $found++;
            foreach ($doubts as $doubt) {
                Safety::flag($site, $doubt);
            }
            $this->line($site->url().'  '.implode(' ', $doubts));
        }
        $this->info("Checked {$looked} websites, {$found} to look at.");

        return self::SUCCESS;
    }
}
