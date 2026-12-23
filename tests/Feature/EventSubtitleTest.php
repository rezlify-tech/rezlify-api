<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('saves a subtitle, shows it to guests and lets it be cleared', function () {
    $this->actingAs(User::factory()->create(), 'sanctum');
    $form = $this->postJson('/api/me/events', ['kind' => 'form', 'title' => 'Members survey', 'subtitle' => 'Takes two minutes', 'status' => 'open'])
        ->assertCreated()->assertJsonPath('data.subtitle', 'Takes two minutes')->json('data');

    $this->getJson("/api/events/{$form['slug']}")->assertOk()->assertJsonPath('data.subtitle', 'Takes two minutes');

    $this->patchJson("/api/me/events/{$form['id']}", ['subtitle' => ''])->assertOk()->assertJsonPath('data.subtitle', null);
    $this->patchJson("/api/me/events/{$form['id']}", ['subtitle' => str_repeat('a', 161)])->assertStatus(422);
});
