<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('starts with no choices, then keeps them', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->getJson('/api/me/rezai/profile')->assertOk()
        ->assertJsonPath('data.done', false)->assertJsonPath('data.theme', 'light')->assertJsonPath('data.news', true);

    $this->putJson('/api/me/rezai/profile', ['theme' => 'dark', 'news' => false, 'role' => 'church_ngo', 'team' => '2-9'])
        ->assertOk()->assertJsonPath('data.done', true);

    // A later change to one thing keeps the rest.
    $this->putJson('/api/me/rezai/profile', ['theme' => 'light'])->assertOk()
        ->assertJsonPath('data.news', false)->assertJsonPath('data.role', 'church_ngo');
    $this->assertDatabaseCount('rezai_profiles', 1);
});

it('refuses unknown choices and strangers', function () {
    $this->getJson('/api/me/rezai/profile')->assertUnauthorized();

    Sanctum::actingAs(User::factory()->create());
    $this->putJson('/api/me/rezai/profile', ['theme' => 'pink'])->assertUnprocessable();
    $this->putJson('/api/me/rezai/profile', ['role' => 'king'])->assertUnprocessable();
});
