<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('makes a flyer on its own, with no registration', function () {
    Sanctum::actingAs(User::factory()->create(['email_verified_at' => now()]));
    $flyer = $this->postJson('/api/me/events', ['kind' => 'flyer', 'title' => 'Youth Conference'])
        ->assertCreated()->assertJsonPath('data.flyer_on', true)->json('data');
    $this->patchJson("/api/me/events/{$flyer['id']}", ['status' => 'open'])->assertOk();

    $this->getJson("/api/events/{$flyer['slug']}")->assertOk()->assertJsonPath('data.kind', 'flyer');
    $this->postJson("/api/events/{$flyer['slug']}/flyer-made")->assertOk();
    $this->postJson("/api/events/{$flyer['slug']}/register", ['name' => 'Ada Bello', 'phone' => '0803 123 4567'])->assertNotFound();
});
