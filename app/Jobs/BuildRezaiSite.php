<?php

namespace App\Jobs;

use App\Models\RezaiProject;
use App\Services\Rezai\Projects;
use App\Services\Rezai\RezaiProblem;
use App\Services\Rezai\RezaiProviderProblem;
use App\Services\Rezai\SiteBuilder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Throwable;

/** Writes (or changes) one website, saying which page it is on as it goes. */
class BuildRezaiSite
{
    use Dispatchable;

    public function __construct(public string $projectId, public string $request) {}

    public function handle(): void
    {
        $project = RezaiProject::find($this->projectId);
        if (! $project || $project->status !== 'working') {
            return;
        }
        @set_time_limit(0);
        ignore_user_abort(true);

        $from = $project->version > 0 ? $project->folder($project->version) : null;
        $next = $project->version + 1;

        try {
            $made = SiteBuilder::build($this->request, (string) config('rezai.model'), $from ? SiteBuilder::open($from) : [], fn (string $soFar) => $this->progress($project, $soFar));

            $project->forceFill(['step' => 'photos'])->save();
            // Whatever was undone is replaced by this.
            File::deleteDirectory($project->folder($next));
            SiteBuilder::save($made['files'], $project->folder($next), $from);

            // The person may have deleted the project while it was being built.
            if (! RezaiProject::whereKey($project->id)->exists()) {
                File::deleteDirectory($project->folder());

                return;
            }

            if ($next === 1 && preg_match('#<title>\s*([^<|–—-]{2,80})#u', $made['files']['index.html'], $title)) {
                $project->title = Str::limit(trim(html_entity_decode($title[1])), 76, '');
            }
            $project->say('ai', $next === 1 ? 'Your website is ready. Look through it, tell me what to change, or publish it.' : 'Done. I changed what you asked for.');
            $project->forceFill(['status' => 'ready', 'step' => null, 'error' => null, 'version' => $next])->save();
            File::deleteDirectory($project->folder($next - (int) config('rezai.versions_kept')));
        } catch (RezaiProviderProblem|ConnectionException $e) {
            report($e);
            $this->fail($project, 'The builder is busy right now. Please try again in a few minutes.');
        } catch (RezaiProblem $e) {
            $this->fail($project, $e->getMessage());
        } catch (Throwable $e) {
            report($e);
            $this->fail($project, 'The website could not be built. Please try again.');
        }
    }

    /** Saves the list of pages only when it changes, not on every few words. */
    private function progress(RezaiProject $project, string $soFar): void
    {
        preg_match_all('/^=== (?:FILE|EDIT): ([A-Za-z0-9_\-\/.]{1,120}) ===/m', $soFar, $started);
        $ended = preg_match_all('/^=== END (?:FILE|EDIT) ===/m', $soFar);
        $pages = [];
        foreach ($started[1] as $i => $file) {
            $pages[] = ['file' => $file, 'done' => $i < $ended];
        }
        if ($pages !== [] && $pages !== $project->pages) {
            $project->forceFill(['step' => 'pages', 'pages' => $pages])->save();
        }
    }

    private function fail(RezaiProject $project, string $message): void
    {
        File::deleteDirectory($project->folder($project->version + 1));
        Projects::refund($project->user_id);
        $message = Str::limit($message, 280);
        $project->say('ai', $message);
        $project->forceFill(['status' => 'failed', 'step' => null, 'error' => $message])->save();
    }
}
