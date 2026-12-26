<?php

use App\Models\EventOrder;
use App\Models\EventRegistration;
use App\Models\User;
use App\Services\Payments\EventRefunds;
use App\Support\Seating;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** An open event with one ticket type, seated as given. */
function stEvent(array $ticket, array $more = []): array
{
    Mail::fake();
    Sanctum::actingAs(User::factory()->create(['email_verified_at' => now()]));

    return test()->postJson('/api/me/events', array_merge([
        'title' => 'Gala Night', 'status' => 'open', 'starts_at' => now()->addWeek()->toIso8601String(), 'max_per_booking' => 10,
        'tickets' => [$ticket + ['name' => 'VIP', 'price_naira' => 0]],
    ], $more))->assertCreated()->json('data');
}

function stBook(array $event, int $n, array $others = [])
{
    return test()->postJson("/api/events/{$event['slug']}/register", [
        'ticket_id' => $event['tickets'][0]['id'], 'name' => "Guest {$n}", 'email' => "guest{$n}@example.com", 'phone' => '0803 123 45'.str_pad((string) $n, 2, '0', STR_PAD_LEFT),
        'others' => array_map(fn ($name) => ['name' => $name], $others),
    ]);
}

it('numbers seats in order, keeps friends in one row and never repeats a seat', function () {
    $event = stEvent(['seating' => 'seats', 'seat_plan' => ['section' => 'A', 'rows' => 2, 'per_row' => 3]]);
    expect($event['tickets'][0]['capacity'])->toBe(6);

    stBook($event, 1)->assertCreated()->assertJsonPath('data.seat', 'Section A · Row 1 · Seat 1');
    // Three together don't fit in the two seats left in row 1.
    stBook($event, 2, ['Bisi Ade', 'Chidi Eze'])->assertCreated()->assertJsonPath('data.seat', 'Section A · Row 2 · Seat 1')
        ->assertJsonPath('data.others.1.seat', 'Section A · Row 2 · Seat 3');
    stBook($event, 3, ['Dayo Ola'])->assertCreated()->assertJsonPath('data.seat', 'Section A · Row 1 · Seat 2');
    stBook($event, 4)->assertStatus(422);

    expect(EventRegistration::query()->distinct()->count('seat_no'))->toBe(6);
});

it('sells a whole table with one payment and gives every seat a ticket', function () {
    Mail::fake();
    config(['services.paystack.base_url' => 'https://api.paystack.co', 'services.paystack.secret_key' => 'sk_test_x', 'rezlify.payments.site_payouts' => 'paystack']);
    Http::preventStrayRequests();
    Http::fake([
        'https://api.paystack.co/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/x']]),
        'https://api.paystack.co/transaction/verify/*' => Http::response(['status' => true, 'data' => ['status' => 'success', 'amount' => 200_000_000, 'currency' => 'NGN', 'fees' => 200_000]]),
    ]);
    $event = stEvent(['price_naira' => 2_000_000, 'seating' => 'tables', 'seat_plan' => ['tables' => 2, 'per_table' => 8, 'first' => 5, 'whole' => true]], ['max_per_booking' => 1]);

    $reference = stBook($event, 1)->assertCreated()->json('reference');
    expect(EventOrder::firstOrFail()->amount)->toBe(200_000_000)->and(EventOrder::firstOrFail()->quantity)->toBe(8);

    $this->postJson("/api/events/{$event['slug']}/orders/{$reference}/check")->assertOk()->assertJsonPath('status', 'paid')
        ->assertJsonPath('data.seat', 'Table 5 · Seat 1')->assertJsonPath('data.others.6.seat', 'Table 5 · Seat 8')->assertJsonPath('data.paid_naira', 2_000_000);
    expect(EventRegistration::count())->toBe(8);

    // A guest's own ticket doesn't claim they paid, or that it was free.
    $guest = EventRegistration::query()->whereNotNull('booked_with')->orderBy('id')->firstOrFail();
    $this->getJson("/api/events/{$event['slug']}/tickets/{$guest->code}")->assertOk()->assertJsonPath('data.table_guest', true)->assertJsonPath('data.paid_naira', 0);

    // A refund gives the whole table back.
    app(EventRefunds::class)->refund(EventOrder::firstOrFail());
    expect(EventRegistration::query()->whereNotNull('seat_no')->count())->toBe(0);
});

it('uses the guest names the buyer gives for a free table', function () {
    $event = stEvent(['seating' => 'tables', 'seat_plan' => ['tables' => 1, 'per_table' => 3, 'whole' => true]], ['max_per_booking' => 1]);

    $this->postJson("/api/events/{$event['slug']}/register", ['ticket_id' => $event['tickets'][0]['id'], 'name' => 'Ada Bello', 'email' => 'ada@example.com', 'table_guests' => ['Bisi Ade', '']])
        ->assertCreated()->assertJsonPath('data.others.0.name', 'Bisi Ade')->assertJsonPath('data.others.1.name', 'Guest 3 of Ada Bello');
});

it('gives the next free seat first', function () {
    $event = stEvent(['seating' => 'tables', 'seat_plan' => ['tables' => 1, 'per_table' => 2]]);
    stBook($event, 1)->assertCreated();
    stBook($event, 2)->assertCreated()->assertJsonPath('data.seat', 'Table 1 · Seat 2');

    expect(Seating::pick(2, 2, [1 => true], 1))->toBe([0])->and(Seating::pick(2, 2, [0 => true, 1 => true], 1))->toBe([]);
});

it('does not move people once tickets are out, but lets rows be added', function () {
    $event = stEvent(['seating' => 'seats', 'seat_plan' => ['rows' => 1, 'per_row' => 4]]);
    stBook($event, 1)->assertCreated()->assertJsonPath('data.seat', 'Row 1 · Seat 1');
    $ticket = fn (array $plan, string $mode = 'seats') => ['tickets' => [['id' => $event['tickets'][0]['id'], 'name' => 'VIP', 'price_naira' => 0, 'seating' => $mode, 'seat_plan' => $plan]]];

    $this->patchJson("/api/me/events/{$event['id']}", $ticket(['rows' => 1, 'per_row' => 9]))->assertStatus(422);
    $this->patchJson("/api/me/events/{$event['id']}", $ticket(['rows' => 1, 'per_row' => 4], 'open'))->assertStatus(422);
    $this->patchJson("/api/me/events/{$event['id']}", $ticket(['rows' => 3, 'per_row' => 4]))->assertOk()->assertJsonPath('data.tickets.0.capacity', 12);
});

it('shows the seat on the public check, and keeps the plan when hosting again', function () {
    $event = stEvent(['seating' => 'tables', 'seat_plan' => ['tables' => 3, 'per_table' => 4]]);
    stBook($event, 1)->assertCreated();
    $code = EventRegistration::firstOrFail()->code;

    $this->getJson("/api/tickets/{$code}/check")->assertOk()->assertJsonPath('data.seat', 'Table 1 · Seat 1');
    $this->postJson("/api/me/events/{$event['id']}/duplicate")->assertCreated()->assertJsonPath('data.tickets.0.seating', 'tables');
});

it('keeps very high prices for whole tables only', function () {
    Sanctum::actingAs(User::factory()->create(['email_verified_at' => now()]));

    $this->postJson('/api/me/events', ['title' => 'Gala Night', 'tickets' => [['name' => 'VIP', 'price_naira' => 2_000_000]]])->assertStatus(422);
});
