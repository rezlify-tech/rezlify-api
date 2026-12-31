<?php

namespace App\Console\Commands;

use App\Jobs\BuildRezaiSite;
use App\Models\RezaiProject;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/** Runs a build the way the screens will, without publishing, and prints the preview link. */
class RezaiDraft extends Command
{
    protected $signature = 'rezai:draft {request : What to build} {--email= : Whose account it goes under}';

    protected $description = 'Build an unpublished Rezlify AI website and show its preview link';

    public function handle(): int
    {
        $user = User::query()->where('email', strtolower((string) $this->option('email')))->first();
        if (! $user) {
            $this->error('No account has that email. Pass --email=you@example.com');

            return self::FAILURE;
        }
        $project = new RezaiProject(['user_id' => $user->id, 'title' => Str::limit((string) $this->argument('request'), 60, '…'), 'preview_token' => Str::random(40)]);
        $project->say('you', (string) $this->argument('request'));
        $project->forceFill(['status' => 'working', 'step' => 'design', 'pages' => []])->save();

        $this->line('Building. This can take a few minutes…');
        $started = microtime(true);
        BuildRezaiSite::dispatchSync($project->id, (string) $this->argument('request'));

        $made = $project->fresh()->present();
        if ($made['status'] !== 'ready') {
            $this->error((string) $made['error']);

            return self::FAILURE;
        }
        $this->info('Built in '.(int) (microtime(true) - $started).' seconds: '.implode(', ', array_column($made['pages'], 'file')));
        $this->line('Preview: '.$made['preview_url']);

        return self::SUCCESS;
    }
}
