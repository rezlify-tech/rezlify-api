<?php

use App\Models\EventOrder;
use App\Models\EventPage;
use App\Models\EventPayout;
use App\Models\EventRegistration;
use App\Models\EventTicketType;
use App\Models\PayoutAccount;
use App\Models\TeamMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function bkrEvent(User $owner): EventPage
{
    $event = new EventPage(['kind' => 'event', 'title' => 'Money Night', 'starts_at' => now()->addDays(10)]);
    $event->user_id = $owner->id;
    $event->slug = 'money-night-'.substr(md5(uniqid()), 0, 6);
    $event->status = 'open';
    $event->save();

    return $event;
}

/** One paid ticket order of N5,000 (N100 commission, N175 Paystack) unless told otherwise. */
function bkrSale(EventPage $event, EventTicketType $ticket, array $more = [], bool $booked = true): EventOrder
{
    $booking = null;
    if ($booked) {
        $booking = new EventRegistration(['event_ticket_type_id' => $ticket->id, 'name' => $more['name'] ?? 'Ada Bello', 'email' => 'ada@example.com']);
        $booking->event_page_id = $event->id;
        $booking->code = EventRegistration::newCode();
        $booking->save();
    }

    return EventOrder::create(array_merge([
        'event_page_id' => $event->id, 'event_ticket_type_id' => $ticket->id, 'event_registration_id' => $booking?->id, 'name' => 'Ada Bello', 'email' => 'ada@example.com', 'phone' => '08031234567',
        'reference' => 'EV-'.strtoupper(substr(md5(uniqid('', true)), 0, 12)), 'quantity' => 1, 'amount' => 500_000, 'provider_fee' => 17_500, 'rezlify_fee' => 10_000,
        'organiser_amount' => 472_500, 'status' => EventOrder::PAID, 'paid_at' => now(), 'release_at' => now()->addDays(11),
    ], $more));
}

beforeEach(function () {
    $this->owner = User::factory()->create(['email_verified_at' => now()]);
    $this->event = bkrEvent($this->owner);
    $this->vip = $this->event->tickets()->create(['name' => 'VIP', 'price_naira' => 5000]);
    $this->regular = $this->event->tickets()->create(['name' => 'Regular', 'price_naira' => 2000]);
    $this->report = fn () => $this->actingAs($this->owner, 'sanctum')->getJson("/api/me/events/{$this->event->id}/money")->assertOk()->json('data');
});

it('adds up so that every naira is accounted for', function () {
    $account = new PayoutAccount(['user_id' => $this->owner->id, 'bank_code' => '058', 'bank_name' => 'GTBank', 'account_number' => '0123456789', 'account_name' => 'Organiser', 'is_default' => true]);
    $account->save();
    $sent = EventPayout::create(['event_page_id' => $this->event->id, 'user_id' => $this->owner->id, 'payout_account_id' => $account->id, 'amount' => 472_500, 'status' => EventPayout::SUCCESSFUL, 'sent_at' => now(), 'provider_reference' => 'rzev-1']);
    $going = EventPayout::create(['event_page_id' => $this->event->id, 'user_id' => $this->owner->id, 'payout_account_id' => $account->id, 'amount' => 188_000, 'status' => EventPayout::PROCESSING]);
    $stuck = EventPayout::create(['event_page_id' => $this->event->id, 'user_id' => $this->owner->id, 'amount' => 472_500, 'status' => EventPayout::FAILED, 'failure_reason' => 'No bank account on file']);

    bkrSale($this->event, $this->vip, ['event_payout_id' => $sent->id]);
    bkrSale($this->event, $this->regular, ['event_payout_id' => $going->id, 'amount' => 200_000, 'rezlify_fee' => 4_000, 'provider_fee' => 8_000, 'organiser_amount' => 188_000]);
    bkrSale($this->event, $this->vip, ['event_payout_id' => $stuck->id]);
    bkrSale($this->event, $this->vip);
    bkrSale($this->event, $this->vip, ['refund_requested_at' => now(), 'refund_days' => 3]);
    bkrSale($this->event, $this->regular, ['status' => EventOrder::REFUNDED, 'quantity' => 2, 'amount' => 400_000, 'refund_amount' => 382_500]);
    // Never sales: still paying, and a payment that came after the seats had gone.
    bkrSale($this->event, $this->vip, ['status' => EventOrder::PENDING, 'paid_at' => null], false);
    bkrSale($this->event, $this->vip, ['status' => EventOrder::REFUNDED], false);

    $r = ($this->report)();
    $t = $r['totals'];

    expect($t['taken'])->toEqual(26000)
        ->and($t['refunded'])->toEqual(4000)
        ->and($t['sent_back'])->toEqual(3825)
        ->and($t['commission'])->toEqual(440)
        ->and($t['paystack'])->toEqual(780)
        ->and($t['yours'])->toEqual(20780)
        ->and($t['taken'] - $t['refunded'])->toEqual($t['commission'] + $t['paystack'] + $t['yours'])
        ->and($t['sent'] + $t['on_the_way'] + $t['waiting'])->toEqual($t['yours'])
        ->and($t['sent'])->toEqual(4725)
        ->and($t['on_the_way'])->toEqual(1880)
        ->and($t['tickets'])->toBe(5)
        ->and($t['refunded_tickets'])->toBe(2)
        ->and(array_sum(array_column($r['waiting'], 'amount')))->toEqual($t['waiting'])
        ->and(array_column($r['ticket_types'], 'name'))->toBe(['VIP', 'Regular'])
        ->and(array_sum(array_column($r['ticket_types'], 'yours')))->toEqual($t['yours'])
        ->and(array_sum(array_column($r['days'], 'taken')))->toEqual(22000)
        ->and($r['transfers'])->toHaveCount(2)
        ->and($r['transfers'][1]['bank'])->toBe('GTBank ****6789');

    $why = implode(' | ', array_column($r['waiting'], 'why'));
    expect($why)->toContain('Add a bank account')->toContain('asked for a refund')->toContain('Due from ');
});

it('counts the day a ticket was paid in Lagos time', function () {
    bkrSale($this->event, $this->vip, ['paid_at' => '2027-03-01 23:30:00']);

    expect(($this->report)()['days'][0]['date'])->toBe('2027-03-02');
});

it('is the owner’s alone', function () {
    $helper = User::factory()->create();
    TeamMember::create(['owner_id' => $this->owner->id, 'email' => strtolower($helper->email), 'user_id' => $helper->id, 'role' => 'manager', 'accepted_at' => now()]);
    $token = $helper->createToken('t')->plainTextToken;
    $url = "/api/me/events/{$this->event->id}/money";

    foreach ([$url, "{$url}.csv"] as $path) {
        app('auth')->forgetGuards();
        $this->getJson($path, ['Authorization' => "Bearer {$token}", 'X-Team' => $this->owner->id])->assertForbidden();
        app('auth')->forgetGuards();
        $this->getJson($path, ['Authorization' => "Bearer {$token}"])->assertNotFound();
    }
});

it('gives a summary with no names, and a full list that cannot run formulas', function () {
    bkrSale($this->event, $this->vip, ['name' => '=HYPERLINK("x")']);
    $url = "/api/me/events/{$this->event->id}/money.csv";
    $this->actingAs($this->owner, 'sanctum');

    $summary = $this->get($url)->assertOk()->streamedContent();
    expect($summary)->toContain('Money taken')->toContain('5000.00')->toContain('4725.00')->not->toContain('HYPERLINK')->not->toContain('ada@example.com');

    $payments = $this->get("{$url}?list=payments")->assertOk()->streamedContent();
    expect($payments)->toContain("\"'=HYPERLINK")->toContain('ada@example.com')->toContain('EV-');
});
