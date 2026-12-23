<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('keeps the details of someone who makes a flyer without registering, for the organiser only', function () {
    $owner = User::factory()->create();
    $this->actingAs($owner, 'sanctum');
    $flyer = $this->postJson('/api/me/events', ['kind' => 'flyer', 'title' => 'Youth Summit', 'status' => 'open'])->assertCreated()->json('data');
    $url = "/api/events/{$flyer['slug']}/flyer-made";

    $this->postJson($url, ['name' => 'Ada Bello', 'contact' => '0803 123 4567'])->assertOk();
    $this->postJson($url, ['name' => 'Ada Bello', 'contact' => '08031234567'])->assertOk();
    $this->postJson($url, ['name' => 'Bola Ade', 'contact' => 'Bola@Example.com'])->assertOk();
    // Already registered, or an older page that sends nothing: counted, not listed.
    $this->postJson($url, ['name' => 'Chidi Obi', 'registered' => true])->assertOk();
    $this->postJson($url)->assertOk();

    $this->getJson("/api/me/events/{$flyer['id']}/flyer-guests")->assertOk()
        ->assertJsonPath('total', 2)
        ->assertJsonPath('data.0.email', 'bola@example.com')
        ->assertJsonPath('data.1.phone', '+2348031234567')
        ->assertJsonPath('data.1.times', 2);

    $this->actingAs(User::factory()->create(), 'sanctum')->getJson("/api/me/events/{$flyer['id']}/flyer-guests")->assertNotFound();
});

it('saves the new ticket designs and colours', function () {
    $this->actingAs(User::factory()->create(), 'sanctum');
    $event = $this->postJson('/api/me/events', ['title' => 'Open Day'])->assertCreated()->json('data');

    $this->patchJson("/api/me/events/{$event['id']}", ['theme' => ['ticket' => 'wrapped', 'tone' => 'emerald']])->assertOk()
        ->assertJsonPath('data.theme.ticket', 'wrapped')
        ->assertJsonPath('data.theme.tone', 'emerald');
});
