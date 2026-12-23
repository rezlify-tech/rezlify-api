<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('says whether a short link is free before it is saved', function () {
    $this->actingAs(User::factory()->create(), 'sanctum');
    $event = $this->postJson('/api/me/events', [
        'title' => 'Agent Training', 'starts_at' => now()->addWeek()->toIso8601String(), 'short_code' => 'agent2027',
    ])->assertCreated()->json('data');

    $check = fn (string $code, string $for = '') => $this->getJson("/api/me/short-link?code={$code}&event={$for}")->assertOk();

    $check('summit2027')->assertJsonPath('available', true);
    $check('AGENT2027')->assertJsonPath('available', false);
    // Its own link is not "taken" from itself.
    $check('agent2027', $event['id'])->assertJsonPath('available', true);
    $check('ab')->assertJsonPath('available', false);
    $check('two--dashes')->assertJsonPath('available', false);
});
