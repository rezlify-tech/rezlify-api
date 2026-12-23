<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('shows the meeting link only to the organiser and ticket holders', function () {
    Sanctum::actingAs(User::factory()->create(['email_verified_at' => now()]));
    $link = 'https://meet.example.com/abc';
    $event = $this->postJson('/api/me/events', ['title' => 'Webinar', 'status' => 'open', 'is_online' => true, 'join_url' => $link])
        ->assertCreated()->assertJsonPath('data.join_url', $link)->json('data');

    $page = $this->getJson("/api/events/{$event['slug']}")->assertOk()->assertJsonPath('data.is_online', true)->assertJsonPath('data.venue', 'Online');
    expect($page->getContent())->not->toContain('meet.example.com');

    $code = $this->postJson("/api/events/{$event['slug']}/register", ['name' => 'Ada Bello', 'phone' => '0803 123 4567'])
        ->assertSuccessful()->json('data.code');
    $this->getJson("/api/events/{$event['slug']}/tickets/{$code}")->assertJsonPath('data.join_url', $link);
});

it('refuses a link that is not https', function () {
    Sanctum::actingAs(User::factory()->create(['email_verified_at' => now()]));

    $this->postJson('/api/me/events', ['title' => 'Webinar', 'is_online' => true, 'join_url' => 'javascript:alert(1)'])->assertStatus(422);
});
