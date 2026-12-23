<?php

use App\Models\EventOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('shows where ticket and form money came from', function () {
    Sanctum::actingAs(User::factory()->create(['email_verified_at' => now()]));
    $event = $this->postJson('/api/me/events', ['title' => 'Worship Night', 'tickets' => [['name' => 'VIP', 'price_naira' => 100]]])->assertCreated()->json('data');
    EventOrder::create([
        'event_page_id' => $event['id'], 'event_ticket_type_id' => $event['tickets'][0]['id'], 'name' => 'Ada Bello', 'email' => 'ada@example.com',
        'reference' => 'EV-ABCDEF123456', 'amount' => 10_000, 'rezlify_fee' => 200, 'organiser_amount' => 9_650,
        'status' => EventOrder::PAID, 'paid_at' => now(), 'release_at' => now()->addDay(),
    ]);

    $this->getJson('/api/me/earnings')->assertOk()
        ->assertJsonPath('data.events.waiting', 9_650)
        ->assertJsonPath('data.events.sold', 1)
        ->assertJsonPath('data.waiting', 9_650);
});
