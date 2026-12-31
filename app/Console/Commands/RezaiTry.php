<?php

namespace App\Console\Commands;

use App\Models\HostedSite;
use App\Models\User;
use App\Services\Hosting\Hosting;
use App\Services\Rezai\RezaiProblem;
use App\Services\Rezai\SiteBuilder;
use Illuminate\Console\Command;

/** Build (or change) a website with Rezlify AI and publish it, to judge a model before the chat screen exists. */
class RezaiTry extends Command
{
    protected $signature = 'rezai:try {request : What to build or change}
        {--model= : provider:model, from rezai:models}
        {--email= : Whose account the website goes under}
        {--name= : The address, as in name.sites.rezlify.com}';

    protected $description = 'Build a website with Rezlify AI and publish it';

    public function handle(): int
    {
        $user = User::query()->where('email', strtolower((string) $this->option('email')))->first();
        $name = strtolower((string) $this->option('name'));
        $model = (string) ($this->option('model') ?: config('rezai.model'));
        if (! $user) {
            $this->error('No account has that email. Pass --email=you@example.com');

            return self::FAILURE;
        }
        $site = HostedSite::query()->where('name', $name)->first();
        if ($site && ($site->user_id !== $user->id || $site->removed_at)) {
            $this->error('That address belongs to someone else, or was removed.');

            return self::FAILURE;
        }
        if (! $site && ($problem = Hosting::nameProblem($name))) {
            $this->error($problem);

            return self::FAILURE;
        }

        $previous = $site?->live_version ? Hosting::folder($site).'/v'.$site->live_version : null;
        $this->line(($previous ? 'Changing' : 'Building')." with {$model}. This can take a few minutes…");
        $started = microtime(true);

        try {
            $made = SiteBuilder::build((string) $this->argument('request'), $model, $previous ? SiteBuilder::open($previous) : []);
        } catch (RezaiProblem $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $site ??= HostedSite::create(['user_id' => $user->id, 'name' => $name]);
        $missing = [];
        Hosting::publish($site, 'ai', function (string $to) use ($made, $previous, &$missing) {
            $saved = SiteBuilder::save($made['files'], $to, $previous);
            $missing = $saved['missing'];

            return ['files' => $saved['files'], 'bytes' => $saved['bytes']];
        });

        $this->info('Live at '.$site->url());
        $this->table(['Seconds', 'Tokens in', 'Tokens out', 'Files written'], [[
            (int) (microtime(true) - $started), $made['input'], $made['output'], implode(', ', $made['changed']),
        ]]);
        if ($missing !== []) {
            $this->warn(count($missing).' photo(s) could not be fetched. '.reset($missing));
        }

        return self::SUCCESS;
    }
}
