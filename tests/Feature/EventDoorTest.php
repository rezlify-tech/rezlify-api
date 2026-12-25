<?php

use App\Models\EventPage;
use App\Models\EventRegistration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** A free event with one guest and a door link. */
function drEvent(): array
{
    Mail::fake();
    $user = User::factory()->create(['email_verified_at' => now()]);
    Sanctum::actingAs($user);
    $event = test()->postJson('/api/me/events', [
        'title' => 'Money Day', 'status' => 'open', 'starts_at' => now()->addDays(2)->toIso8601String(),
        'tickets' => [['name' => 'Regular', 'price_naira' => 0]],
    ])->assertCreated()->json('data');
    test()->postJson("/api/events/{$event['slug']}/register", [
        'ticket_id' => $event['tickets'][0]['id'], 'name' => 'Ada Obi Bello', 'email' => 'ada@example.com', 'phone' => '0803 123 4567',
    ])->assertCreated();
    $token = test()->postJson("/api/me/events/{$event['id']}/door")->assertOk()->json('data.token');

    return [$event, EventRegistration::firstOrFail()->code, ['X-Door-Token' => $token]];
}

function drScan(array $headers, string $code, string $ref, string $gate = 'Gate 1')
{
    return test()->postJson('/api/door/scans', ['gate' => $gate, 'scans' => [['code' => $code, 'at' => now()->toIso8601String(), 'ref' => $ref]]], $headers);
}

it('says whether a ticket is real without showing who holds it', function () {
    [, $code] = drEvent();

    test()->getJson('/api/tickets/'.strtolower($code).'/check')->assertOk()
        ->assertJsonPath('data.status', 'valid')->assertJsonPath('data.name', 'Ada B.')
        ->assertJsonMissing(['email' => 'ada@example.com']);
    test()->getJson('/api/tickets/AAAAAAAAAA/check')->assertNotFound();
});

it('tells door staff how many are in, and sends their phones no guest list', function () {
    [, $code, $headers] = drEvent();

    $body = test()->getJson('/api/door/list', $headers)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('in', 0)->getContent();
    expect($body)->not->toContain($code)->not->toContain('Ada')->not->toContain('ada@example.com');

    drScan($headers, $code, 'one')->assertOk();
    test()->getJson('/api/door/list', $headers)->assertJsonPath('in', 1);
});

it('lets a ticket in once, however many phones scan it', function () {
    [, $code, $headers] = drEvent();

    drScan($headers, $code, 'one')->assertOk()->assertJsonPath('results.0.result', 'in');
    drScan($headers, $code, 'one')->assertOk()->assertJsonPath('results.0.result', 'in');
    drScan($headers, $code, 'two', 'Gate 2')->assertOk()->assertJsonPath('results.0.result', 'used')->assertJsonPath('results.0.gate', 'Gate 1');
    drScan($headers, 'AAAAAAAAAA', 'three')->assertOk()->assertJsonPath('results.0.result', 'unknown');
    test()->getJson("/api/tickets/{$code}/check")->assertJsonPath('data.status', 'used');
});

it('does not let a refunded ticket in', function () {
    [, $code, $headers] = drEvent();
    EventRegistration::query()->update(['cancelled_at' => now()]);

    drScan($headers, $code, 'one')->assertOk()->assertJsonPath('results.0.result', 'refunded');
    expect(EventRegistration::firstOrFail()->checked_in_at)->toBeNull();
});

it('stops when the organiser turns the link off, and after the event', function () {
    [$event, , $headers] = drEvent();

    $this->travel(6)->days();
    test()->getJson('/api/door/list', $headers)->assertStatus(410);
    $this->travelBack();
    test()->deleteJson("/api/me/events/{$event['id']}/door")->assertOk();
    test()->getJson('/api/door/list', $headers)->assertStatus(410);
    expect(EventPage::firstOrFail()->door_token)->toBeNull();
});

it('does not copy the door link to the next event, or let a stranger make one', function () {
    [$event] = drEvent();

    test()->postJson("/api/me/events/{$event['id']}/duplicate")->assertCreated();
    expect(EventPage::query()->whereNotNull('door_token')->count())->toBe(1);
    Sanctum::actingAs(User::factory()->create(['email_verified_at' => now()]));
    test()->postJson("/api/me/events/{$event['id']}/door")->assertNotFound();
});
