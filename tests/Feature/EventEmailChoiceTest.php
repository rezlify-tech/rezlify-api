<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('emails a registration only when the organiser wants it', function () {
    config(['mail.default' => 'array']);
    $sent = fn () => Mail::mailer()->getSymfonyTransport()->messages()->count();
    Sanctum::actingAs(User::factory()->create(['email_verified_at' => now()]));

    $event = $this->postJson('/api/me/events', ['title' => 'Open Day', 'status' => 'open'])
        ->assertCreated()->assertJsonPath('data.send_email', true)->json('data');
    $this->postJson("/api/events/{$event['slug']}/register", ['name' => 'Ada Bello', 'email' => 'ada@example.com'])->assertCreated();
    expect($sent())->toBe(1);

    $this->patchJson("/api/me/events/{$event['id']}", ['send_email' => false])->assertOk();
    $this->postJson("/api/events/{$event['slug']}/register", ['name' => 'Bola Ade', 'email' => 'bola@example.com'])->assertCreated();
    expect($sent())->toBe(1);

    $this->postJson('/api/me/events', ['kind' => 'form', 'title' => 'Survey'])->assertCreated()->assertJsonPath('data.send_email', false);
});
