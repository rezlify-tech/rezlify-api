<?php

use App\Models\Setting;
use App\Jobs\BuildRezaiSite;
use App\Jobs\PlanRezaiSite;
use App\Models\RezaiProject;
use App\Models\User;
use App\Services\Rezai\Projects;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/rz-plan-'.uniqid();
    config(['rezai.path' => $this->root, 'rezai.model' => 'gemini:test-model', 'rezai.keys' => ['gemini' => 'k'], 'rezai.daily_plans' => 3, 'rezai.queue' => false]);
    Setting::set('rezai_free_daily', '5');
    Setting::set('rezai_cost_new', '1');
    Http::preventStrayRequests();
    Sanctum::actingAs($this->user = User::factory()->create());
    Bus::fake();
});

afterEach(fn () => File::deleteDirectory($this->root));

function rezaiPlanAnswers(string ...$texts): void
{
    $sequence = Http::sequence();
    foreach ($texts as $text) {
        $candidate = ['candidates' => [['content' => ['parts' => [['text' => $text]]], 'finishReason' => 'STOP']]];
        // A plan is asked for whole; a build arrives as it is written.
        str_starts_with($text, '===') ? $sequence->push('data: '.json_encode($candidate)."\n\n") : $sequence->push($candidate);
    }
    Http::fake(['generativelanguage.googleapis.com/*' => $sequence]);
}

function rezaiLastPlanJob(): PlanRezaiSite
{
    return Bus::dispatchedAfterResponse(PlanRezaiSite::class)->last();
}

it('plans first, changes the plan when asked, and builds only once approved', function () {
    rezaiPlanAnswers('A salon site in green.', 'A salon site in blue.', "=== FILE: index.html ===\n<!doctype html><title>Salon</title>\n=== END FILE ===");
    $id = $this->postJson('/api/me/rezai', ['request' => 'A website for my salon in Akure', 'plan' => true])
        ->assertStatus(202)->assertJsonPath('data.step', 'plan')->json('data.id');
    rezaiLastPlanJob()->handle();

    $this->getJson("/api/me/rezai/{$id}")->assertJsonPath('data.status', 'ready')->assertJsonPath('data.version', 0)
        ->assertJsonPath('data.plan_open', true)->assertJsonPath('data.messages.1.kind', 'proposal')
        ->assertJsonMissingPath('data.messages.1.brief');
    expect(Projects::left($this->user->id))->toBe(5)->and(Projects::plansLeft($this->user->id))->toBe(2)
        ->and(Bus::dispatchedAfterResponse(BuildRezaiSite::class))->toHaveCount(0);

    $this->postJson("/api/me/rezai/{$id}/changes", ['request' => 'Make it blue', 'plan' => true])->assertStatus(202);
    $again = rezaiLastPlanJob();
    expect($again->previous)->toBe('A salon site in green.')->and($again->brief)->toBe("A website for my salon in Akure\nAlso: Make it blue");
    $again->handle();

    $this->postJson("/api/me/rezai/{$id}/build")->assertStatus(202);
    $job = Bus::dispatchedAfterResponse(BuildRezaiSite::class)->last();
    expect($job->brief)->toContain('Make it blue')->toContain('A salon site in blue.');
    $job->handle();
    $this->getJson("/api/me/rezai/{$id}")->assertJsonPath('data.version', 1)->assertJsonPath('data.plan_open', false);
    expect(Projects::left($this->user->id))->toBe(4);
    $this->postJson("/api/me/rezai/{$id}/build")->assertStatus(422);
});

it('takes the plan along when they switch back to Build and type', function () {
    rezaiPlanAnswers('A salon site.');
    $id = $this->postJson('/api/me/rezai', ['request' => 'A website for my salon in Akure', 'plan' => true])->json('data.id');
    rezaiLastPlanJob()->handle();
    $this->postJson("/api/me/rezai/{$id}/changes", ['request' => 'Go ahead, add prices'])->assertStatus(202);
    expect(Bus::dispatchedAfterResponse(BuildRezaiSite::class)->last()->brief)
        ->toContain('A website for my salon')->toContain('add prices')->toContain('A salon site.');
});

it('drops a stopped plan, gives the plan back, and limits plans in a day', function () {
    Http::fake();
    $id = $this->postJson('/api/me/rezai', ['request' => 'A website for my salon in Akure', 'plan' => true])->json('data.id');
    $job = rezaiLastPlanJob();
    $this->postJson("/api/me/rezai/{$id}/stop")->assertJsonPath('data.status', 'failed');
    $job->handle();
    Http::assertNothingSent();
    expect(Projects::plansLeft($this->user->id))->toBe(3)->and(Projects::left($this->user->id))->toBe(5)
        ->and(RezaiProject::findOrFail($id)->pendingPlan())->toBeNull();

    config(['rezai.daily_plans' => 0]);
    $this->postJson('/api/me/rezai', ['request' => 'A website for my other shop', 'plan' => true])->assertStatus(422);
});
