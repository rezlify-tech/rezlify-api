<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

it('lets the organiser choose how many one person can book', function () {
    Mail::fake();
    $this->actingAs(User::factory()->create(), 'sanctum');
    $event = $this->postJson('/api/me/events', [
        'title' => 'School Outing', 'status' => 'open', 'starts_at' => now()->addWeek()->toIso8601String(),
        'tickets' => [['name' => 'Regular', 'price_naira' => 0]],
    ])->assertCreated()->assertJsonPath('data.max_per_booking', 1)->json('data');
    $url = "/api/me/events/{$event['id']}";
    $join = fn (int $others, string $phone) => $this->postJson("/api/events/{$event['slug']}/register", [
        'ticket_id' => $event['tickets'][0]['id'], 'name' => 'Ada Bello', 'phone' => $phone,
        'others' => array_map(fn ($i) => "Guest Number {$i}", $others ? range(1, $others) : []),
    ]);

    $join(1, '0803 123 4561')->assertStatus(422);

    $this->patchJson($url, ['max_per_booking' => 8])->assertOk()->assertJsonPath('data.max_per_booking', 8);
    $join(7, '0803 123 4562')->assertCreated()->assertJsonCount(7, 'data.others');

    $this->patchJson($url, ['max_per_booking' => 1])->assertOk();
    $join(1, '0803 123 4563')->assertStatus(422);
    $join(0, '0803 123 4564')->assertCreated();

    $this->patchJson($url, ['max_per_booking' => 21])->assertStatus(422);
});
