<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Services\Sites\VercelDomains;
use App\Support\Emails;
use Illuminate\Console\Command;

/**
 * Own domains waiting for their DNS records: checks each hourly (for two weeks after it was added),
 * and emails the owner as soon as it works, so they don't have to keep checking.
 */
class CheckSiteDomains extends Command
{
    protected $signature = 'sites:check-domains';

    protected $description = 'Check business webpages\' own domains that are waiting for DNS, and tell owners once they work';

    public function handle(VercelDomains $vercel): int
    {
        if (! $vercel->configured()) {
            return self::SUCCESS;
        }

        $connected = 0;
        Site::query()
            ->whereNotNull('custom_domain')
            ->whereNull('domain_verified_at')
            ->where('updated_at', '>=', now()->subDays(14))
            ->with('shop.user')
            ->limit(200)
            ->get()
            ->each(function (Site $site) use ($vercel, &$connected) {
                try {
                    if ($vercel->status($site->custom_domain)['connected']) {
                        $site->forceFill(['domain_verified_at' => now()])->save();
                        Emails::siteDomainConnected($site);
                        $connected++;
                    }
                } catch (\Throwable $e) {
                    report($e);
                }
            });

        $this->info("{$connected} domain(s) connected.");

        return self::SUCCESS;
    }
}
