<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('lets a form be filled many times unless the organiser says once', function () {
    $this->actingAs(User::factory()->create(), 'sanctum');
    $form = $this->postJson('/api/me/events', ['kind' => 'form', 'title' => 'Survey', 'status' => 'open'])
        ->assertCreated()->assertJsonPath('data.one_per_person', false)->json('data');
    $url = "/api/events/{$form['slug']}/register";

    $this->postJson($url, ['email' => 'ada@example.com'])->assertCreated();
    $this->postJson($url, ['email' => 'ada@example.com'])->assertCreated();

    $this->patchJson("/api/me/events/{$form['id']}", ['one_per_person' => true])->assertOk()->assertJsonPath('data.one_per_person', true);
    $this->postJson($url, ['email' => 'ADA@example.com'])->assertStatus(422);
    $this->postJson($url, [])->assertStatus(422);
    $this->postJson($url, ['phone' => '0803 123 4567'])->assertCreated();
    $this->postJson($url, ['phone' => '+234 803 123 4567', 'email' => 'new@example.com'])->assertStatus(422);
});

it('knows a person by the email question on the form', function () {
    $this->actingAs(User::factory()->create(), 'sanctum');
    $form = $this->postJson('/api/me/events', [
        'kind' => 'form', 'title' => 'Sign up', 'status' => 'open', 'one_per_person' => true,
        'questions' => [['id' => 'mailaddr', 'label' => 'Email', 'type' => 'email', 'required' => true]],
    ])->assertCreated()->json('data');
    $url = "/api/events/{$form['slug']}/register";

    $this->postJson($url, ['answers' => ['mailaddr' => 'ada@example.com']])->assertCreated();
    $this->postJson($url, ['answers' => ['mailaddr' => 'Ada@example.com']])->assertStatus(422);
});
