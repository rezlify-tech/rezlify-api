<?php

use App\Models\EventRegistration;
use App\Models\User;
use App\Support\LiveCode;
use App\Support\TicketMail;
use App\Models\EventPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** An open free event with a door link, and one guest. */
function ltEvent(bool $live = true): array
{
    Mail::fake();
    Sanctum::actingAs(User::factory()->create(['email_verified_at' => now()]));
    $event = test()->postJson('/api/me/events', [
        'title' => 'Gala Night', 'status' => 'open', 'starts_at' => now()->addDay()->toIso8601String(), 'live_tickets' => $live,
        'tickets' => [['name' => 'VIP', 'price_naira' => 0]],
    ])->assertCreated()->json('data');
    $token = test()->postJson("/api/me/events/{$event['id']}/door")->assertOk()->json('data.token');
    test()->postJson("/api/events/{$event['slug']}/register", ['ticket_id' => $event['tickets'][0]['id'], 'name' => 'Ada Bello', 'email' => 'ada@example.com'])->assertCreated();

    return [$event, $token, EventRegistration::firstOrFail()];
}

function ltScan(string $token, string $code, string $ref, bool $override = false)
{
    return test()->withHeader('X-Door-Token', $token)->postJson('/api/door/scans', [
        'gate' => 'Gate 1', 'scans' => [['code' => $code, 'at' => now()->toIso8601String(), 'ref' => $ref, 'override' => $override]],
    ]);
}

it('lets in the code on screen now, and not a picture of an old one', function () {
    [, $token, $guest] = ltEvent();
    $old = LiveCode::text($guest, LiveCode::window() - 4);

    ltScan($token, $old, 'a1')->assertOk()->assertJsonPath('results.0.result', 'not_live')->assertJsonPath('results.0.name', 'Ada Bello');
    ltScan($token, $guest->code, 'a2')->assertJsonPath('results.0.result', 'not_live');
    ltScan($token, LiveCode::text($guest, LiveCode::window()), 'a3')->assertJsonPath('results.0.result', 'in');
    // The same answer if the reply was lost and the phone asks again.
    ltScan($token, $old, 'a3')->assertJsonPath('results.0.result', 'in');
    ltScan($token, LiveCode::text($guest, LiveCode::window()), 'a4')->assertJsonPath('results.0.result', 'used');
});

it('keeps the ticket code out of the changing code and refuses a forged one', function () {
    [$event, $token, $guest] = ltEvent();
    $text = LiveCode::text($guest, LiveCode::window());

    expect($text)->not->toContain($guest->code);
    ltScan($token, substr($text, 0, -1).($text[-1] === '0' ? '1' : '0'), 'b1')->assertJsonPath('results.0.result', 'unknown');
    $this->getJson("/api/events/{$event['slug']}/tickets/{$guest->code}")->assertOk()
        ->assertJsonPath('data.live.id', $guest->id)->assertJsonPath('data.live.secret', LiveCode::secret($guest))->assertJsonPath('event.live_tickets', true);
});

it('lets staff admit after checking ID, and take back a wrong let-in', function () {
    [, $token, $guest] = ltEvent();

    ltScan($token, $guest->code, 'c1', true)->assertJsonPath('results.0.result', 'in');
    $this->withHeader('X-Door-Token', $token)->postJson('/api/door/undo', ['ref' => 'someone-else'])->assertStatus(422);
    $this->withHeader('X-Door-Token', $token)->postJson('/api/door/undo', ['ref' => 'c1'])->assertOk();
    expect($guest->fresh()->checked_in_at)->toBeNull();
    ltScan($token, LiveCode::text($guest, LiveCode::window()), 'c2')->assertJsonPath('results.0.result', 'in');
});

it('leaves normal tickets as they were', function () {
    [$event, $token, $guest] = ltEvent(false);

    $this->getJson("/api/events/{$event['slug']}/tickets/{$guest->code}")->assertOk()->assertJsonPath('data.live', null);
    ltScan($token, $guest->code, 'd1')->assertJsonPath('results.0.result', 'in');
});

it('cannot be turned on once people hold pictures, but can be turned off', function () {
    [$event] = ltEvent(false);
    $this->patchJson("/api/me/events/{$event['id']}", ['live_tickets' => true])->assertStatus(422);

    EventPage::query()->whereKey($event['id'])->update(['live_tickets' => true]);
    $this->patchJson("/api/me/events/{$event['id']}", ['live_tickets' => false])->assertOk()->assertJsonPath('data.live_tickets', false);
});

it('emails a link without a QR picture or code to read off', function () {
    [$event, , $guest] = ltEvent();
    $data = TicketMail::data(EventPage::query()->findOrFail($event['id']), $guest, false);
    $html = view('emails.ticket', $data)->render();

    expect($data['live'])->toBeTrue()->and($html)->not->toContain("/qr/{$guest->code}")->not->toContain(">{$guest->code}<")->toContain('Open your live ticket');
});
