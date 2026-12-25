<?php

use App\Models\EventOrder;
use App\Models\EventPage;
use App\Models\EventPayout;
use App\Models\EventRegistration;
use App\Models\IdentityVerification;
use App\Models\PayoutAccount;
use App\Models\User;
use App\Services\Payments\EventTicketPayments;
use App\Services\Payments\EventTicketPayouts;
use App\Support\TicketMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** An organiser with an approved ID and a bank account, a paid event, and one ticket bought. */
function rfSale(array $more = []): array
{
    Mail::fake();
    config(['services.paystack.base_url' => 'https://api.paystack.co', 'services.paystack.secret_key' => 'sk_test_x', 'rezlify.payments.site_payouts' => 'paystack']);
    Http::preventStrayRequests();
    Http::fake([
        'https://api.paystack.co/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/x']]),
        'https://api.paystack.co/transaction/verify/*' => Http::response(['status' => true, 'data' => ['status' => 'success', 'amount' => 500_000, 'currency' => 'NGN', 'fees' => 17_500]]),
        'https://api.paystack.co/transferrecipient' => Http::response(['status' => true, 'data' => ['recipient_code' => 'RCP_test']]),
        'https://api.paystack.co/transfer' => Http::response(['status' => true, 'message' => 'ok', 'data' => ['status' => 'success']]),
        'https://api.paystack.co/refund' => Http::response(['status' => true, 'message' => 'ok', 'data' => ['status' => 'pending']]),
    ]);

    $user = User::factory()->create(['email_verified_at' => now()]);
    $account = new PayoutAccount(['user_id' => $user->id, 'bank_code' => '058', 'bank_name' => 'GTBank', 'account_number' => '0123456789', 'account_name' => 'Organiser', 'is_default' => true]);
    $account->forceFill(['verified_at' => now()])->save();
    (new IdentityVerification)->forceFill(['user_id' => $user->id, 'type' => 'bvn', 'provider' => 'paystack', 'provider_reference' => 'CUS_test', 'id_last4' => '1234', 'id_hash' => 'test', 'name_on_record' => 'Organiser', 'first_name' => 'Organiser', 'last_name' => 'One', 'liveness_score' => 0, 'status' => 'approved'])->save();
    Sanctum::actingAs($user);

    $event = test()->postJson('/api/me/events', array_merge([
        'title' => 'Money Day', 'status' => 'open', 'starts_at' => now()->addDays(10)->toIso8601String(), 'refunds' => true, 'refund_days' => 3,
        'tickets' => [['name' => 'VIP', 'price_naira' => 5000, 'capacity' => 1]],
    ], $more))->assertCreated()->json('data');

    test()->postJson("/api/events/{$event['slug']}/register", [
        'ticket_id' => $event['tickets'][0]['id'], 'name' => 'Ada Bello', 'email' => 'ada@example.com', 'phone' => '0803 123 4567',
    ])->assertCreated();
    app(EventTicketPayments::class)->sync(EventOrder::firstOrFail());

    $code = EventRegistration::firstOrFail()->code;

    return [$event, EventOrder::firstOrFail(), "/api/events/{$event['slug']}/tickets/{$code}", $code];
}

function rfAsk(string $ticket, array $more = [])
{
    return test()->postJson("{$ticket}/refund", array_merge(['email' => 'ada@example.com', 'reason' => 'I can no longer attend.'], $more));
}

it('lets only the person with the buying email ask, and holds that money until answered', function () {
    [$event, $order, $ticket] = rfSale();

    test()->getJson($ticket)->assertOk()->assertJsonPath('data.refund.state', 'open')->assertJsonPath('data.refund.amount_naira', 4825);
    rfAsk($ticket, ['email' => 'someone@example.com'])->assertStatus(422);
    rfAsk($ticket)->assertCreated()->assertJsonPath('data.state', 'asked');
    rfAsk($ticket)->assertStatus(422);

    $this->travel(20)->days();
    expect(app(EventTicketPayouts::class)->releaseDue())->toBe(0)->and(EventPayout::count())->toBe(0);

    test()->getJson("/api/me/events/{$event['id']}/refunds")->assertOk()->assertJsonPath('data.0.state', 'waiting')->assertJsonPath('data.0.reason', 'I can no longer attend.');
});

it('sends the price less the Paystack charge back and frees the seat when the organiser agrees', function () {
    [$event, $order, $ticket, $code] = rfSale();
    rfAsk($ticket)->assertCreated();

    test()->postJson("/api/me/events/{$event['id']}/refunds/{$order->id}/approve")->assertOk();
    test()->postJson("/api/me/events/{$event['id']}/refunds/{$order->id}/approve")->assertStatus(422);

    expect(EventPage::firstOrFail()->registrations_count)->toBe(0)
        ->and(EventRegistration::firstOrFail()->cancelled_at)->not->toBeNull();
    test()->postJson("/api/me/events/{$event['id']}/checkin", ['code' => $code])->assertStatus(422);
    test()->getJson($ticket)->assertOk()->assertJsonPath('data.cancelled', true)->assertJsonPath('data.refund.state', 'refunded');

    $this->artisan('eventtickets:run')->assertSuccessful();
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/refund') && $request['amount'] === 482_500);
    expect(EventOrder::firstOrFail()->status)->toBe(EventOrder::REFUNDED)->and(EventPayout::count())->toBe(0);

    test()->postJson("/api/events/{$event['slug']}/register", [
        'ticket_id' => $event['tickets'][0]['id'], 'name' => 'Ada Bello', 'email' => 'ada@example.com', 'phone' => '0803 123 4567',
    ])->assertCreated();
});

it('pays the organiser after the event when they decline', function () {
    [$event, $order, $ticket] = rfSale();
    rfAsk($ticket)->assertCreated();
    test()->postJson("/api/me/events/{$event['id']}/refunds/{$order->id}/decline")->assertOk();
    test()->getJson($ticket)->assertJsonPath('data.refund.state', 'declined');

    $this->travel(20)->days();
    expect(app(EventTicketPayouts::class)->releaseDue())->toBe(1)
        ->and(EventPayout::firstOrFail()->amount)->toBe(472_500);

    test()->postJson("/api/me/events/{$event['id']}/refunds/{$order->id}/approve")->assertStatus(422);
});

it('gives no button when refunds are off, but the organiser can still refund money we hold', function () {
    [$event, $order, $ticket] = rfSale(['refunds' => false]);

    test()->getJson($ticket)->assertOk()->assertJsonPath('data.refund', null);
    rfAsk($ticket)->assertStatus(422);
    test()->postJson("/api/me/events/{$event['id']}/refunds/{$order->id}/approve")->assertOk();
    expect(EventOrder::firstOrFail()->status)->toBe(EventOrder::REFUND_DUE)->and(EventOrder::firstOrFail()->refund_amount)->toBe(482_500);
});

it('closes the asking time the chosen days before the event', function () {
    [, , $ticket] = rfSale();

    $this->travel(8)->days();
    rfAsk($ticket)->assertStatus(422);
    test()->getJson($ticket)->assertJsonPath('data.refund', null);
});

it('keeps form money until the asking time ends', function () {
    [, $order] = rfSale(['kind' => 'form', 'starts_at' => null, 'refund_days' => 7]);

    $this->travel(5)->days();
    expect(app(EventTicketPayouts::class)->releaseDue())->toBe(0);
    $this->travel(3)->days();
    expect(app(EventTicketPayouts::class)->releaseDue())->toBe(1);
});

it('takes a refund out of a payment to the organiser that has not gone yet', function () {
    [$event, $order] = rfSale(['refunds' => false]);
    PayoutAccount::query()->delete();
    $this->travel(20)->days();
    app(EventTicketPayouts::class)->releaseDue();
    expect(EventPayout::firstOrFail()->status)->toBe(EventPayout::FAILED);

    test()->postJson("/api/me/events/{$event['id']}/refunds/{$order->id}/approve")->assertOk();

    expect(EventPayout::count())->toBe(0)->and(EventOrder::firstOrFail()->event_payout_id)->toBeNull();
});

it('will not refund money already sent to the organiser', function () {
    [$event, $order] = rfSale(['refunds' => false]);
    $this->travel(20)->days();
    app(EventTicketPayouts::class)->releaseDue();

    test()->postJson("/api/me/events/{$event['id']}/refunds/{$order->id}/approve")->assertStatus(422);
    expect(EventOrder::firstOrFail()->status)->toBe(EventOrder::PAID);
});

it('refunds everyone and closes registration for a cancelled event', function () {
    [$event] = rfSale(['refunds' => false]);

    test()->postJson("/api/me/events/{$event['id']}/refunds/all")->assertStatus(422);
    test()->postJson("/api/me/events/{$event['id']}/refunds/all", ['confirm' => true])->assertOk()->assertJsonPath('refunded', 1);

    expect(EventPage::firstOrFail()->status)->toBe('closed')->and(EventOrder::firstOrFail()->status)->toBe(EventOrder::REFUND_DUE);
});

it('keeps another organiser away', function () {
    [$event, $order] = rfSale();
    Sanctum::actingAs(User::factory()->create(['email_verified_at' => now()]));

    test()->getJson("/api/me/events/{$event['id']}/refunds")->assertNotFound();
    test()->postJson("/api/me/events/{$event['id']}/refunds/{$order->id}/approve")->assertNotFound();
});

it('tells the ticket holder to bring ID and how long they may ask', function () {
    [, $order] = rfSale();
    $registration = EventRegistration::firstOrFail();
    $event = EventPage::firstOrFail();

    $html = view('emails.ticket', TicketMail::data($event, $registration, true))->render();

    expect($html)->toContain('valid ID')->toContain('ask for a refund');
});
