<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('gives the thank-you and next link only after submitting, and starts on the photo design', function () {
    Sanctum::actingAs(User::factory()->create(['email_verified_at' => now()]));
    $link = 'https://chat.example.com/group';
    $form = $this->postJson('/api/me/events', ['title' => 'Sign up', 'kind' => 'form', 'status' => 'open', 'thanks_message' => 'See you soon', 'redirect_url' => $link])
        ->assertCreated()->assertJsonPath('data.design', 'photo')->json('data');

    expect($this->getJson("/api/events/{$form['slug']}")->assertOk()->getContent())->not->toContain('chat.example.com');

    $this->postJson("/api/events/{$form['slug']}/register", [])
        ->assertSuccessful()->assertJsonPath('data.after.url', $link)->assertJsonPath('data.after.message', 'See you soon');
});
