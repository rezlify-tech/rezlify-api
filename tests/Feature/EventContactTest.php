<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('shows an organiser’s number only when they add it', function () {
    $this->actingAs(User::factory()->create(), 'sanctum');
    $form = $this->postJson('/api/me/events', ['kind' => 'form', 'title' => 'Members survey', 'status' => 'open'])
        ->assertCreated()->assertJsonPath('data.contact_phone', null)->json('data');
    $url = "/api/me/events/{$form['id']}";

    $this->patchJson($url, ['contact_phone' => '0816 820 8565'])->assertOk()->assertJsonPath('data.contact_phone', '+2348168208565');
    $this->getJson("/api/events/{$form['slug']}")->assertOk()->assertJsonPath('data.contact_phone', '+2348168208565');
    $this->patchJson($url, ['contact_phone' => '12345'])->assertStatus(422);
    $this->patchJson($url, ['contact_phone' => null])->assertOk()->assertJsonPath('data.contact_phone', null);
});
