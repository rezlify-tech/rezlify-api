<?php

namespace App\Jobs;

use App\Models\RezaiProject;
use App\Services\Rezai\Documents;
use App\Services\Rezai\Pictures;
use App\Services\Rezai\Planner;
use App\Services\Rezai\Projects;
use App\Services\Rezai\RezaiProblem;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Str;
use Throwable;

/** Writes the plan for a website, or for a change to one. Builds nothing and costs no build. */
class PlanRezaiSite implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    /**
     * @param  string  $request  the message this answers
     * @param  string  $brief  everything asked for so far
     * @param  list<array{role: string, id: string}>  $pictures
     */
    public function __construct(public string $projectId, public string $request, public string $brief, public ?string $previous = null, public array $pictures = []) {}

    public function handle(): void
    {
        $project = $this->waiting();
        if (! $project) {
            return;
        }
        @set_time_limit(0);
        ignore_user_abort(true);

        try {
            $found = collect($this->pictures)
                ->map(fn (array $p) => ['role' => $p['role'], 'path' => Documents::path($project->user_id, $p)])
                ->filter(fn (array $p) => $p['path'] !== null)->values()->all();
            $plan = Planner::write($this->brief, $this->previous, $project->sitePages(), $found);

            // Stopped, deleted or replaced while it was being written.
            if (! $project = $this->waiting()) {
                return;
            }
            $project->say('ai', $plan, ['kind' => 'proposal', 'brief' => $this->brief, 'pictures' => $this->pictures]);
            $project->forceFill(['status' => 'ready', 'step' => null, 'error' => null])->save();
        } catch (RezaiProblem $e) {
            // Providers' own troubles are RezaiProblems too, but their words are not for the owner.
            $this->giveUp($e instanceof \App\Services\Rezai\RezaiProviderProblem ? 'The builder is busy right now. Please try again in a few minutes.' : $e->getMessage());
            if ($e instanceof \App\Services\Rezai\RezaiProviderProblem) {
                report($e);
            }
        } catch (ConnectionException $e) {
            report($e);
            $this->giveUp('The builder is busy right now. Please try again in a few minutes.');
        } catch (Throwable $e) {
            report($e);
            $this->giveUp('The plan could not be written. Please try again.');
        }
    }

    public function failed(?Throwable $e): void
    {
        $this->giveUp('The plan could not be written. Please try again.');
    }

    /** The project, while it still waits for this plan. */
    private function waiting(): ?RezaiProject
    {
        $project = RezaiProject::find($this->projectId);
        $asked = $project ? collect($project->messages)->where('from', 'you')->last() : null;

        return $project && $project->status === 'working' && $project->step === 'plan' && str_starts_with($asked['text'] ?? '', $this->request) ? $project : null;
    }

    private function giveUp(string $message): void
    {
        if (! $project = $this->waiting()) {
            return;
        }
        Projects::planRefund($project->user_id);
        $message = Str::limit($message, 280);
        $project->say('ai', $message);
        $project->forceFill(['status' => 'failed', 'step' => null, 'error' => $message])->save();
    }
}
