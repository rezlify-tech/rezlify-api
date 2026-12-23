<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('emails a designed ticket with its QR code, and the same words as plain text', function () {
    config(['mail.default' => 'array', 'rezlify.web_url' => 'https://www.rezlify.com']);
    $this->actingAs(User::factory()->create(), 'sanctum');
    $event = $this->postJson('/api/me/events', [
        'title' => 'Praise <Night>', 'status' => 'open', 'starts_at' => now()->addWeek()->toIso8601String(), 'venue' => 'Town Hall',
    ])->assertCreated()->json('data');

    $code = $this->postJson("/api/events/{$event['slug']}/register", ['name' => 'Ada Bello', 'email' => 'ticket@example.com'])
        ->assertCreated()->json('data.code');

    $email = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->first()->getOriginalMessage();
    expect($email->getHtmlBody())->toContain("/e/{$event['slug']}/qr/{$code}")->toContain('Town Hall')->toContain('Praise &lt;Night&gt;')
        ->and($email->getTextBody())->toContain("Ticket code: {$code}");
});
