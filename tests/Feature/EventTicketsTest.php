<?php

use App\Models\EventOrder;
use App\Models\EventPayout;
use App\Models\EventRegistration;
use App\Models\PayoutAccount;
use App\Models\User;
use App\Services\Payments\EventTicketPayments;
use App\Services\Payments\EventTicketPayouts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function tixPaystack(int $paidKobo = 500_000, string $status = 'success'): void
{
    Mail::fake();
    config(['services.paystack.base_url' => 'https://api.paystack.co', 'services.paystack.secret_key' => 'sk_test_x', 'rezlify.payments.site_payouts' => 'paystack']);
    Http::fake([
        'https://api.paystack.co/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/x']]),
        'https://api.paystack.co/transaction/verify/*' => Http::response(['status' => true, 'data' => ['status' => $status, 'amount' => $paidKobo, 'currency' => 'NGN', 'fees' => 17_500]]),
        'https://api.paystack.co/transferrecipient' => Http::response(['status' => true, 'data' => ['recipient_code' => 'RCP_test']]),
        'https://api.paystack.co/transfer' => Http::response(['status' => true, 'message' => 'ok', 'data' => ['status' => 'success']]),
    ]);
}

function tixEvent(array $more = []): array
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    Sanctum::actingAs($user);
    $event = test()->postJson('/api/me/events', array_merge([
        'title' => 'Worship Night', 'status' => 'open', 'starts_at' => now()->addWeek()->toIso8601String(),
        'tickets' => [['name' => 'VIP', 'price_naira' => 5000, 'capacity' => 1]],
    ], $more))->assertCreated()->json('data');

    return [$user, $event];
}

function tixBuy(array $event, string $phone = '0803 123 4567')
{
    return test()->postJson("/api/events/{$event['slug']}/register", [
        'ticket_id' => $event['tickets'][0]['id'], 'name' => 'Ada Bello', 'email' => 'ada@example.com', 'phone' => $phone,
    ]);
}

it('makes no ticket until Paystack confirms the money, and only once', function () {
    tixPaystack();
    [, $event] = tixEvent();

    $reference = tixBuy($event)->assertCreated()->assertJsonPath('pay_url', 'https://checkout.paystack.com/x')->json('reference');
    expect(EventRegistration::count())->toBe(0);

    $check = "/api/events/{$event['slug']}/orders/{$reference}/check";
    $this->postJson($check)->assertOk()->assertJsonPath('status', 'paid');
    $this->postJson($check)->assertOk();

    $order = EventOrder::firstOrFail();
    expect(EventRegistration::count())->toBe(1)
        ->and($order->rezlify_fee)->toBe(10_000)
        ->and($order->organiser_amount)->toBe(500_000 - 10_000 - 17_500);
});

it('keeps the last seat for the person paying', function () {
    tixPaystack();
    [, $event] = tixEvent();

    tixBuy($event)->assertCreated();
    tixBuy($event, '0803 123 4568')->assertStatus(422);
});

it('counts nothing when less than the price arrives', function () {
    tixPaystack(100);
    [, $event] = tixEvent();
    tixBuy($event)->assertCreated();

    app(EventTicketPayments::class)->sync(EventOrder::firstOrFail());

    expect(EventRegistration::count())->toBe(0)->and(EventOrder::firstOrFail()->status)->toBe(EventOrder::PENDING);
});

it('frees the seat when nobody pays', function () {
    tixPaystack(0, 'abandoned');
    [, $event] = tixEvent();
    tixBuy($event)->assertCreated();

    $this->travel(31)->minutes();
    app(EventTicketPayments::class)->sync(EventOrder::firstOrFail());

    expect(EventOrder::firstOrFail()->status)->toBe(EventOrder::EXPIRED);
});

it('pays the organiser once, after the event', function () {
    tixPaystack();
    [$user, $event] = tixEvent();
    $account = new PayoutAccount(['user_id' => $user->id, 'bank_code' => '058', 'bank_name' => 'GTBank', 'account_number' => '0123456789', 'account_name' => 'Organiser', 'is_default' => true]);
    $account->forceFill(['verified_at' => now()])->save();
    (new \App\Models\IdentityVerification)->forceFill(['user_id' => $user->id, 'type' => 'bvn', 'provider' => 'paystack', 'provider_reference' => 'CUS_test', 'id_last4' => '1234', 'id_hash' => 'test', 'name_on_record' => 'Organiser', 'first_name' => 'Organiser', 'last_name' => 'One', 'liveness_score' => 0, 'status' => 'approved'])->save();
    tixBuy($event)->assertCreated();
    app(EventTicketPayments::class)->sync(EventOrder::firstOrFail());

    expect(app(EventTicketPayouts::class)->releaseDue())->toBe(0);

    $this->travel(9)->days();
    expect(app(EventTicketPayouts::class)->releaseDue())->toBe(1)
        ->and(app(EventTicketPayouts::class)->releaseDue())->toBe(0)
        ->and(EventPayout::firstOrFail()->status)->toBe(EventPayout::SUCCESSFUL)
        ->and(EventPayout::firstOrFail()->amount)->toBe(472_500);
});

it('asks for a date before selling, and will not delete an event with money in it', function () {
    tixPaystack();
    Sanctum::actingAs(User::factory()->create(['email_verified_at' => now()]));
    $this->postJson('/api/me/events', ['title' => 'No date', 'status' => 'open', 'tickets' => [['name' => 'VIP', 'price_naira' => 5000]]])->assertStatus(422);

    [$user, $event] = tixEvent();
    tixBuy($event)->assertCreated();
    Sanctum::actingAs($user);
    $this->deleteJson("/api/me/events/{$event['id']}")->assertStatus(422);
});
