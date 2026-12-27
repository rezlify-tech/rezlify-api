<?php

use App\Enums\ShopStatus;
use App\Models\Booking;
use App\Models\City;
use App\Models\PayoutAccount;
use App\Models\Setting;
use App\Models\Shop;
use App\Models\State;
use App\Models\User;
use App\Services\Bookings\BookingMoney;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'rezlify.payments.provider' => 'fake', 'rezlify.payments.site_payouts' => 'paystack',
        'services.paystack.secret_key' => 'sk_test_x', 'services.paystack.base_url' => 'https://api.paystack.co',
        'rezlify.listings.disk' => 'public',
    ]);
    Mail::fake();
    Notification::fake();
    Storage::fake('public');
    app()['env'] = 'staging';
    Setting::set('bookings_paystack', 'on');
    $this->seed(StateCitySeeder::class);

    $ondo = State::where('slug', 'ondo')->first();
    $this->maker = User::factory()->create(['name' => 'Kola Adeyemi']);
    $this->maker->forceFill(['verified_at' => now()])->save();
    PayoutAccount::create([
        'user_id' => $this->maker->id, 'bank_code' => '058', 'bank_name' => 'GTBank', 'account_number' => '0123456789',
        'account_last4' => '6789', 'account_name' => 'Kola Adeyemi', 'is_default' => true,
    ])->forceFill(['verified_at' => now()])->save();
    $this->shop = new Shop(['name' => 'Kola Couture', 'description' => 'Native wears.', 'kind' => 'artisan', 'trade' => 'tailor', 'service_modes' => ['walk_in'],
        'state_id' => $ondo->id, 'city_id' => City::where('state_id', $ondo->id)->value('id'), 'address' => '9 Arakale Road']);
    $this->shop->user_id = $this->maker->id;
    $this->shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now(), 'services_status' => 'active'])->save();
    $this->maker = $this->maker->fresh();
    $this->customer = User::factory()->create()->fresh();

    $this->paystack = (object) ['paid' => [], 'lookup' => null, 'down' => false];
    $paystack = $this->paystack;
    Http::preventStrayRequests();
    Http::fake(function ($request) use ($paystack) {
        $url = $request->url();
        $ok = fn (array $data) => Http::response(['status' => true, 'data' => $data]);
        $ref = basename($url);

        return match (true) {
            str_contains($url, '/transaction/initialize') => $ok(['authorization_url' => 'https://checkout.paystack.com/abc'.$request['amount'], 'reference' => $request['reference']]),
            str_contains($url, '/transaction/verify/') => $ok(['status' => isset($paystack->paid[$ref]) ? 'success' : 'abandoned', 'amount' => $paystack->paid[$ref] ?? 0, 'currency' => 'NGN']),
            str_contains($url, '/refund') => $ok(['status' => 'pending']),
            str_contains($url, '/transferrecipient') => $ok(['recipient_code' => 'RCP_1']),
            str_contains($url, '/transfer/verify/') => $paystack->lookup ? $ok(['status' => $paystack->lookup]) : Http::response(['status' => false, 'message' => 'Transfer not found'], 404),
            str_ends_with($url, '/transfer') => $paystack->down ? throw new \Illuminate\Http\Client\ConnectionException('timeout') : $ok(['status' => 'success']),
            default => Http::response([], 500),
        };
    });
});

/** A ₦20,000 invoice from the tailor, not yet paid. */
function bpsQuoted(): string
{
    Sanctum::actingAs(test()->customer);
    $id = test()->post('/api/shops/'.test()->shop->slug.'/bookings', [
        'trade' => 'tailor', 'mode' => 'walk_in', 'when' => now('Africa/Lagos')->addDays(10)->format('Y-m-d'), 'note' => 'Two senators for a wedding.',
        'details' => ['garment' => 'Senator or kaftan', 'for_whom' => 'Man', 'how_many' => 2, 'fabric' => "I'll bring the fabric", 'measure' => 'Measure me'],
    ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
    bpsInvoice($id, 20000);

    return $id;
}

function bpsInvoice(string $id, int $naira): void
{
    Sanctum::actingAs(test()->maker);
    test()->postJson("/api/bookings/{$id}/invoice", ['items' => [['label' => 'Sewing', 'amount' => $naira]]])->assertOk();
    Sanctum::actingAs(test()->customer);
}

/** Customer taps Pay. Returns the Paystack reference of that try. */
function bpsStart(string $id): string
{
    test()->postJson("/api/bookings/{$id}/pay")->assertOk();

    return (string) Booking::findOrFail($id)->payments()->latest('id')->value('provider_reference');
}

function bpsNotice(string $event, string $reference): void
{
    $body = json_encode(['event' => $event, 'data' => ['reference' => $reference]]);
    test()->call('POST', '/api/webhooks/paystack', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', $body, 'sk_test_x')], $body)->assertOk();
}

function bpsPaid(): string
{
    $id = bpsQuoted();
    $ref = bpsStart($id);
    test()->paystack->paid[$ref] = 2_000_000;
    bpsNotice('charge.success', $ref);

    return $id;
}

function bpsCalls(string $part): int
{
    return Http::recorded(fn ($r) => str_contains($r->url(), $part))->count();
}

it('takes the booking payment on Paystack and counts it only when confirmed', function () {
    $id = bpsQuoted();
    $this->postJson("/api/bookings/{$id}/pay")->assertOk()
        ->assertJsonPath('data.payment.method', 'paystack')
        ->assertJsonPath('data.payment.payUrl', 'https://checkout.paystack.com/abc2000000');
    $booking = Booking::findOrFail($id);
    $ref = (string) $booking->payments()->value('provider_reference');

    // ₦100 Rezlify fee; Paystack 1.5% plus ₦100 = ₦400, from the artisan.
    expect([(int) $booking->fee_amount, $booking->processor_fee, (int) $booking->artisan_amount])->toBe([10_000, 40_000, 1_950_000]);

    bpsNotice('charge.success', $ref);
    expect($booking->fresh()->status)->toBe(Booking::QUOTED);

    $this->paystack->paid[$ref] = 2_000_000;
    $this->travel(10)->seconds();
    $this->getJson("/api/bookings/{$id}")->assertJsonPath('data.status', 'paid');
    bpsNotice('charge.success', $ref);
    expect($booking->ledgerEntries()->where('account', 'escrow')->count())->toBe(1);
});

it('sends back money paid on an old quote', function () {
    $id = bpsQuoted();
    $old = bpsStart($id);
    bpsInvoice($id, 30000);
    $this->paystack->paid[$old] = 2_000_000;
    bpsNotice('charge.success', $old);
    bpsNotice('charge.success', $old);

    expect(Booking::findOrFail($id)->status)->toBe(Booking::QUOTED)
        ->and(bpsCalls('/refund'))->toBe(1);
});

it('sends back money paid after the customer cancelled', function () {
    $id = bpsQuoted();
    $ref = bpsStart($id);
    $this->postJson("/api/bookings/{$id}/cancel")->assertOk();
    $this->paystack->paid[$ref] = 2_000_000;
    bpsNotice('charge.success', $ref);

    expect(Booking::findOrFail($id)->status)->toBe(Booking::CANCELLED)
        ->and(bpsCalls('/refund'))->toBe(1);
});

it('pays the artisan by Paystack transfer', function () {
    $id = bpsPaid();
    $this->postJson("/api/bookings/{$id}/confirm")->assertOk();
    $booking = Booking::findOrFail($id);

    expect($booking->payout()->first()->status)->toBe('successful')
        ->and((int) $booking->payout()->first()->amount)->toBe(1_950_000)
        ->and((int) $booking->ledgerEntries()->where('account', 'processor_fees')->sum('amount'))->toBe(40_000);
});

it('never pays the artisan twice after a timeout', function () {
    $id = bpsPaid();
    $this->paystack->down = true;
    $this->postJson("/api/bookings/{$id}/confirm")->assertOk();
    expect(Booking::findOrFail($id)->payout()->first()->status)->toBe('failed');

    $this->paystack->down = false;
    $this->paystack->lookup = 'success';
    $sent = Http::recorded(fn ($r) => str_ends_with($r->url(), '/transfer'))->count();
    $this->artisan('bookings:release-due')->assertSuccessful();

    expect(Booking::findOrFail($id)->payout()->first()->status)->toBe('successful')
        ->and(Http::recorded(fn ($r) => str_ends_with($r->url(), '/transfer'))->count())->toBe($sent);
});

it('refunds through Paystack when the artisan cannot do the job', function () {
    $id = bpsPaid();
    Sanctum::actingAs($this->maker);
    $this->postJson("/api/bookings/{$id}/refund")->assertOk()->assertJsonPath('data.status', 'refunded');

    Http::assertSent(fn ($r) => str_contains($r->url(), '/refund') && $r['amount'] === 2_000_000);
});

it('splits a disputed booking between the two', function () {
    $id = bpsPaid();
    $this->postJson("/api/bookings/{$id}/dispute", ['reason' => array_key_first(\App\Models\BookingDispute::REASONS), 'description' => 'Only one was delivered.'])->assertOk();
    app(BookingMoney::class)->resolve(Booking::findOrFail($id), User::factory()->create(), 'split', 500_000, 'Half the work was done.');

    $booking = Booking::findOrFail($id);
    expect((int) $booking->artisan_amount)->toBe(1_450_000)
        ->and((int) $booking->payout()->first()->amount)->toBe(1_450_000);
    Http::assertSent(fn ($r) => str_contains($r->url(), '/refund') && $r['amount'] === 500_000);
});

it('stays closed on a live server until switched on', function () {
    Setting::set('bookings_paystack', 'off');
    Sanctum::actingAs($this->customer);
    $id = $this->post('/api/shops/'.$this->shop->slug.'/bookings', [
        'trade' => 'tailor', 'mode' => 'walk_in', 'when' => now('Africa/Lagos')->addDays(10)->format('Y-m-d'), 'note' => 'Two senators for a wedding.',
        'details' => ['garment' => 'Senator or kaftan', 'for_whom' => 'Man', 'how_many' => 2, 'fabric' => "I'll bring the fabric", 'measure' => 'Measure me'],
    ], ['Accept' => 'application/json'])->json('data.id');
    Sanctum::actingAs($this->maker);

    $this->postJson("/api/bookings/{$id}/invoice", ['items' => [['label' => 'Sewing', 'amount' => 20000]]])->assertStatus(422);
});
