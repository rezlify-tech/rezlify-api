<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('sends ticket emails in the organiser’s name, with replies going to them', function () {
    config(['mail.default' => 'array']);
    $this->actingAs(User::factory()->create(), 'sanctum');
    $event = $this->postJson('/api/me/events', [
        'title' => 'Youth Summit', 'status' => 'open', 'starts_at' => now()->addWeek()->toIso8601String(),
    ])->assertCreated()->json('data');

    $this->patchJson("/api/me/events/{$event['id']}", ['sender_name' => 'Grace Church', 'reply_to' => 'office@gracechurch.org'])
        ->assertOk()->assertJsonPath('data.sender_name', 'Grace Church');
    $this->patchJson("/api/me/events/{$event['id']}", ['sender_name' => 'Rezlify Support'])->assertStatus(422);
    $this->patchJson("/api/me/events/{$event['id']}", ['reply_to' => 'not an address'])->assertStatus(422);
    // Guests are never shown these.
    $this->getJson("/api/events/{$event['slug']}")->assertOk()->assertJsonMissingPath('data.reply_to');

    $this->postJson("/api/events/{$event['slug']}/register", ['name' => 'Ada Bello', 'email' => 'ada@example.com'])->assertCreated();

    $email = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->first()->getOriginalMessage();
    expect($email->getFrom()[0]->getName())->toBe('Grace Church via Rezlify')
        ->and($email->getReplyTo()[0]->getAddress())->toBe('office@gracechurch.org');
});
