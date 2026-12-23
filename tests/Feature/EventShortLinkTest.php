<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('gives a page a short link that nobody else can take', function () {
    $this->actingAs(User::factory()->create(), 'sanctum');
    $make = fn (string $title) => $this->postJson('/api/me/events', ['kind' => 'form', 'title' => $title, 'status' => 'open'])->assertCreated()->json('data');
    $first = $make('Members survey');
    $second = $make('Second survey');

    $this->patchJson("/api/me/events/{$first['id']}", ['short_code' => 'Agent2027'])->assertOk()->assertJsonPath('data.short_code', 'agent2027');
    $this->getJson('/api/short/AGENT2027')->assertOk()->assertJsonPath('slug', $first['slug']);
    // Saving again with its own ending is fine; another page can't have it.
    $this->patchJson("/api/me/events/{$first['id']}", ['short_code' => 'agent2027'])->assertOk();
    $this->patchJson("/api/me/events/{$second['id']}", ['short_code' => 'agent2027'])->assertStatus(422);
    $this->patchJson("/api/me/events/{$second['id']}", ['short_code' => 'two words'])->assertStatus(422);

    $this->postJson("/api/me/events/{$first['id']}/duplicate")->assertSuccessful()->assertJsonPath('data.short_code', null);

    $this->patchJson("/api/me/events/{$first['id']}", ['short_code' => null])->assertOk();
    $this->getJson('/api/short/agent2027')->assertNotFound();
});
