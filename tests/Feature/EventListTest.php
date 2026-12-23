<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('lists an organiser with more than one event', function () {
    Sanctum::actingAs(User::factory()->create(['email_verified_at' => now()]));
    $this->postJson('/api/me/events', ['kind' => 'flyer', 'title' => 'First Meeting'])->assertCreated();
    $this->postJson('/api/me/events', ['kind' => 'flyer', 'title' => 'Second Meeting'])->assertCreated();

    $this->getJson('/api/me/events')->assertOk()->assertJsonCount(2, 'data');
});
