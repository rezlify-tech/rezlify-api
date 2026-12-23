<?php

use App\Models\EventRegistration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

it('collects what the organiser asks for about each extra person', function () {
    Mail::fake();
    $this->actingAs(User::factory()->create(), 'sanctum');
    $event = $this->postJson('/api/me/events', [
        'title' => 'Agent Training', 'status' => 'open', 'max_per_booking' => 5, 'starts_at' => now()->addWeek()->toIso8601String(),
        'tickets' => [['name' => 'Regular', 'price_naira' => 0]],
        'questions' => [['id' => 'church01', 'label' => 'Your church', 'type' => 'text', 'required' => true]],
    ])->assertCreated()->assertJsonPath('data.group_fields.email', 'optional')->json('data');

    $this->patchJson("/api/me/events/{$event['id']}", ['group_fields' => ['email' => 'off', 'phone' => 'required', 'questions' => true]])
        ->assertOk()->assertJsonPath('data.group_fields.phone', 'required');

    $join = fn (array $person) => $this->postJson("/api/events/{$event['slug']}/register", [
        'ticket_id' => $event['tickets'][0]['id'], 'name' => 'Ada Bello', 'phone' => '0803 123 4567',
        'answers' => ['church01' => 'Grace'], 'others' => [$person],
    ]);

    $join(['name' => 'Bola Ade', 'answers' => ['church01' => 'Hope']])->assertStatus(422);
    $join(['name' => 'Bola Ade', 'phone' => '0803 765 4321'])->assertStatus(422);
    expect(EventRegistration::count())->toBe(0);

    $join(['name' => 'Bola Ade', 'phone' => '0803 765 4321', 'email' => 'bola@example.com', 'answers' => ['church01' => 'Hope']])->assertCreated();
    $bola = EventRegistration::query()->where('name', 'Bola Ade')->firstOrFail();
    expect($bola->phone)->toBe('+2348037654321')
        // Not asked for, so not kept.
        ->and($bola->email)->toBeNull()
        ->and($bola->answers['church01'])->toBe('Hope');
});
