<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('keeps the ticket design the organiser chose', function () {
    Sanctum::actingAs(User::factory()->create(['email_verified_at' => now()]));
    $event = $this->postJson('/api/me/events', ['title' => 'Tech Saturday', 'status' => 'open', 'theme' => ['ticket' => 'badge']])
        ->assertCreated()->assertJsonPath('data.theme.ticket', 'badge')->json('data');
    $code = $this->postJson("/api/events/{$event['slug']}/register", ['name' => 'Ada Bello', 'phone' => '0803 123 4567'])->assertCreated()->json('data.code');

    $this->getJson("/api/events/{$event['slug']}/tickets/{$code}")->assertOk()->assertJsonPath('data.paid_naira', 0)->assertJsonPath('event.theme.ticket', 'badge');
    $this->patchJson("/api/me/events/{$event['id']}", ['theme' => ['ticket' => 'nonsense']])->assertStatus(422);
});
