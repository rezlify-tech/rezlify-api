<?php

use App\Enums\ShopStatus;
use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\BookingPayout;
use App\Models\City;
use App\Models\LedgerEntry;
use App\Models\PayoutAccount;
use App\Models\Setting;
use App\Models\Shop;
use App\Models\State;
use App\Models\User;
use App\Notifications\RezlifyEmail;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** An approved tailor in Akure. Pass $canBePaid = false for one with no ID check or bank account. */
function moneyArtisan(bool $canBePaid = true): Shop
{
    $ondo = State::where('slug', 'ondo')->first();
    $owner = User::factory()->create(['name' => 'Kola Adeyemi']);
    if ($canBePaid) {
        $owner->forceFill(['verified_at' => now()])->save();
        $account = new PayoutAccount([
            'bank_code' => '090110',
            'bank_name' => 'VFD Microfinance Bank',
            'account_number' => '1012345678',
            'account_name' => 'KOLA ADEYEMI',
            'is_default' => true,
        ]);
        $account->user_id = $owner->id;
        $account->forceFill(['verified_at' => now()])->save();
    }

    $shop = new Shop([
        'name' => 'Kola Couture',
        'description' => 'Native and English wears for men and women.',
        'kind' => 'artisan',
        'trade' => 'tailor',
        'service_modes' => ['walk_in'],
        'state_id' => $ondo->id,
        'city_id' => City::where('state_id', $ondo->id)->where('slug', 'akure')->value('id'),
        'address' => '9 Arakale Road, Akure',
    ]);
    $shop->user_id = $owner->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now(), 'services_status' => 'active'])->save();

    return $shop;
}

/** The customer books the tailor and the tailor accepts. Returns the booking id. */
function moneyAcceptedBooking(): string
{
    Sanctum::actingAs(test()->customer);
    $id = test()->post('/api/shops/'.test()->shop->slug.'/bookings', [
        'trade' => 'tailor',
        'mode' => 'walk_in',
        'when' => now('Africa/Lagos')->addDays(10)->format('Y-m-d'),
        'note' => 'Two senators for a wedding, long sleeves.',
        'details' => [
            'garment' => 'Senator or kaftan',
            'for_whom' => 'Man',
            'how_many' => 2,
            'fabric' => "I'll bring the fabric",
            'measure' => 'Measure me',
        ],
    ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

    Sanctum::actingAs(test()->maker);
    test()->postJson("/api/bookings/{$id}/accept", ['reply' => 'Come on Saturday.'])->assertOk();

    return $id;
}

/** Accepted, invoiced for ₦20,000 and paid. Returns the booking id. Leaves the customer signed in. */
function moneyPaidBooking(): string
{
    $id = moneyAcceptedBooking();
    Sanctum::actingAs(test()->maker);
    test()->postJson("/api/bookings/{$id}/invoice", ['items' => [
        ['label' => 'Sewing: 2 senators', 'amount' => 15000],
        ['label' => 'Buttons and lining', 'amount' => 5000],
    ]])->assertOk();

    Sanctum::actingAs(test()->customer);
    test()->postJson("/api/bookings/{$id}/pay")->assertOk();
    test()->postJson("/api/bookings/{$id}/simulate-payment")->assertOk()->assertJsonPath('data.status', 'paid');

    return $id;
}

beforeEach(function () {
    config(['rezlify.payments.provider' => 'fake', 'rezlify.payments.fake_transfers_fail' => false]);
    $this->seed(StateCitySeeder::class);
    Notification::fake();
    Storage::fake('public');
    config(['rezlify.listings.disk' => 'public']);

    $this->shop = moneyArtisan();
    $this->maker = $this->shop->user->fresh();
    $this->customer = User::factory()->create(['name' => 'Tunde Bello'])->fresh();
});

it('lets the artisan send an invoice, and only shows the fee to the artisan', function () {
    $id = moneyAcceptedBooking();

    Sanctum::actingAs($this->maker);
    $this->getJson("/api/bookings/{$id}")->assertJsonPath('data.can.invoice', true);

    $this->postJson("/api/bookings/{$id}/invoice", ['items' => [['label' => 'Thread', 'amount' => 200]]])
        ->assertUnprocessable(); // below the ₦500 minimum
    $this->postJson("/api/bookings/{$id}/invoice", ['items' => [['label' => 'Sewing', 'amount' => 150.5]]])
        ->assertUnprocessable(); // whole naira only

    $this->postJson("/api/bookings/{$id}/invoice", [
        'items' => [['label' => 'Sewing: 2 senators', 'amount' => 15000], ['label' => 'Buttons and lining', 'amount' => 5000]],
        'note' => 'Ready in 5 days.',
    ])->assertOk()
        ->assertJsonPath('data.status', 'quoted')
        ->assertJsonPath('data.invoice.total', 20000)
        ->assertJsonPath('data.invoice.fee', 100)
        ->assertJsonPath('data.invoice.artisanAmount', 19900);
    Notification::assertSentTo($this->customer, RezlifyEmail::class, fn ($n) => $n->kind === 'booking_invoiced');

    Sanctum::actingAs($this->customer);
    $this->getJson("/api/bookings/{$id}")
        ->assertJsonPath('data.invoice.customerTotal', 20000)
        ->assertJsonPath('data.invoice.fee', null)
        ->assertJsonPath('data.invoice.artisanAmount', null)
        ->assertJsonPath('data.can.pay', true);

    // Customers can't send invoices.
    $this->postJson("/api/bookings/{$id}/invoice", ['items' => [['label' => 'Sewing', 'amount' => 1000]]])->assertForbidden();
});

it('needs the artisan to be able to receive money before invoicing', function () {
    $this->shop = moneyArtisan(canBePaid: false);
    $this->maker = $this->shop->user->fresh();
    $id = moneyAcceptedBooking();

    Sanctum::actingAs($this->maker);
    $this->postJson("/api/bookings/{$id}/invoice", ['items' => [['label' => 'Sewing', 'amount' => 15000]]])
        ->assertUnprocessable()
        ->assertJsonFragment(['message' => 'Verify your ID and add your bank account before sending invoices, so we can pay you.']);
});

it('adds the payment charge to what the customer pays', function () {
    Setting::set('booking_charge_naira', 50);
    $id = moneyAcceptedBooking();

    Sanctum::actingAs($this->maker);
    $this->postJson("/api/bookings/{$id}/invoice", ['items' => [['label' => 'Sewing', 'amount' => 10000]]])->assertOk()
        ->assertJsonPath('data.invoice.artisanAmount', 9900); // the charge never comes out of the artisan's money

    Sanctum::actingAs($this->customer);
    $this->postJson("/api/bookings/{$id}/pay")->assertOk()
        ->assertJsonPath('data.invoice.customerTotal', 10050)
        ->assertJsonPath('data.payment.amount', 10050);
});

it('gives the customer an account to pay into, and reuses it', function () {
    $id = moneyAcceptedBooking();
    Sanctum::actingAs($this->maker);
    $this->postJson("/api/bookings/{$id}/invoice", ['items' => [['label' => 'Sewing', 'amount' => 15000]]])->assertOk();

    Sanctum::actingAs($this->customer);
    $first = $this->postJson("/api/bookings/{$id}/pay")->assertOk()->json('data.payment.accountNumber');
    expect($first)->not->toBeNull();
    expect($this->postJson("/api/bookings/{$id}/pay")->json('data.payment.accountNumber'))->toBe($first);

    // The artisan never sees the account details.
    Sanctum::actingAs($this->maker);
    $this->getJson("/api/bookings/{$id}")->assertJsonPath('data.payment', null);
    $this->postJson("/api/bookings/{$id}/pay")->assertForbidden();
});

it('holds the money once paid, and a paid booking can no longer be cancelled', function () {
    $id = moneyPaidBooking();

    expect(LedgerEntry::balance('escrow'))->toBe(2_000_000);
    Notification::assertSentTo($this->maker, RezlifyEmail::class, fn ($n) => $n->kind === 'booking_paid_artisan');

    $this->getJson("/api/bookings/{$id}")
        ->assertJsonPath('data.can.cancel', false)
        ->assertJsonPath('data.can.confirm', true)
        ->assertJsonPath('data.can.dispute', true)
        ->assertJsonPath('data.can.receipt', true);
    $this->postJson("/api/bookings/{$id}/cancel")->assertStatus(409);

    // Paying twice (the notice repeats) changes nothing.
    $this->postJson("/api/bookings/{$id}/simulate-payment")->assertNotFound();
    expect(LedgerEntry::balance('escrow'))->toBe(2_000_000);
});

it('pays the artisan, less the ₦100 fee, when the customer confirms', function () {
    $id = moneyPaidBooking();

    Sanctum::actingAs($this->maker);
    $this->postJson("/api/bookings/{$id}/done")->assertOk()->assertJsonPath('data.can.done', false);

    Sanctum::actingAs($this->customer);
    $this->postJson("/api/bookings/{$id}/confirm")->assertOk()->assertJsonPath('data.status', 'completed');
    $this->postJson("/api/bookings/{$id}/confirm")->assertStatus(409);

    expect(LedgerEntry::balance('escrow'))->toBe(0)
        ->and(LedgerEntry::balance('platform_fees'))->toBe(10_000)
        ->and(LedgerEntry::balance('artisan_payable'))->toBe(0); // paid out

    $payout = Booking::find($id)->payout;
    expect($payout->status)->toBe(BookingPayout::SUCCESSFUL)
        ->and($payout->amount)->toBe(1_990_000);
    Notification::assertSentTo($this->maker, RezlifyEmail::class, fn ($n) => $n->kind === 'booking_completed_artisan');
    expect($this->shop->fresh()->stars_count)->toBe(1); // a happy paid job earns a star
    Notification::assertSentTo($this->customer, RezlifyEmail::class, fn ($n) => $n->kind === 'booking_completed');
});

it('pays the artisan automatically when nobody reports a problem in time', function () {
    $id = moneyPaidBooking();
    Sanctum::actingAs($this->maker);
    $this->postJson("/api/bookings/{$id}/done")->assertOk();

    $this->artisan('bookings:release-due')->assertSuccessful();
    expect(Booking::find($id)->status)->toBe(Booking::PAID); // not yet

    $this->travel(49)->hours();
    $this->artisan('bookings:release-due')->assertSuccessful();
    expect(Booking::find($id)->status)->toBe(Booking::COMPLETED)
        ->and(LedgerEntry::balance('escrow'))->toBe(0);
});

it('retries a payout that failed', function () {
    config(['rezlify.payments.fake_transfers_fail' => true]);
    $id = moneyPaidBooking();
    $this->postJson("/api/bookings/{$id}/confirm")->assertOk();
    expect(Booking::find($id)->payout->status)->toBe(BookingPayout::FAILED)
        ->and(LedgerEntry::balance('artisan_payable'))->toBe(1_990_000);

    config(['rezlify.payments.fake_transfers_fail' => false]);
    $this->travel(1)->minutes();
    $this->artisan('bookings:release-due')->assertSuccessful();
    expect(Booking::find($id)->payout->status)->toBe(BookingPayout::SUCCESSFUL)
        ->and(LedgerEntry::balance('artisan_payable'))->toBe(0);
});

it('lets the artisan refund a paid booking they cannot do', function () {
    $id = moneyPaidBooking();

    Sanctum::actingAs($this->maker);
    $this->postJson("/api/bookings/{$id}/refund")->assertOk()->assertJsonPath('data.status', 'refunded');

    expect(LedgerEntry::balance('escrow'))->toBe(0)
        ->and(LedgerEntry::balance('refunds'))->toBe(2_000_000)
        ->and(LedgerEntry::balance('platform_fees'))->toBe(0)
        ->and($this->shop->fresh()->stars_count)->toBe(0); // no star for a refunded job
    Notification::assertSentTo($this->customer, RezlifyEmail::class, fn ($n) => $n->kind === 'booking_refunded');
});

it('holds the money when the customer reports a problem, and staff decide', function () {
    $id = moneyPaidBooking();
    Sanctum::actingAs($this->maker);
    $this->postJson("/api/bookings/{$id}/done")->assertOk();

    Sanctum::actingAs($this->customer);
    $this->postJson("/api/bookings/{$id}/dispute", ['reason' => 'not_as_agreed', 'description' => 'Too short'])
        ->assertUnprocessable(); // needs more detail
    $this->postJson("/api/bookings/{$id}/dispute", [
        'reason' => 'not_as_agreed',
        'description' => 'I asked for long sleeves and got short sleeves.',
    ])->assertOk()->assertJsonPath('data.status', 'disputed')->assertJsonPath('data.can.confirm', false);

    // Not paid automatically while disputed.
    $this->travel(3)->days();
    $this->artisan('bookings:release-due');
    expect(Booking::find($id)->status)->toBe(Booking::DISPUTED);

    // Only staff can see and decide.
    $this->getJson('/api/admin/bookings')->assertNotFound();
    $staff = User::factory()->create();
    $staff->forceFill(['role' => UserRole::Moderator])->save();
    Sanctum::actingAs($staff->fresh());

    $this->getJson('/api/admin/bookings')
        ->assertOk()
        ->assertJsonPath('meta.counts.disputed', 1)
        ->assertJsonPath('data.0.dispute.reason', "It wasn't what we agreed")
        ->assertJsonPath('data.0.invoice.held', 20000);

    $this->postJson("/api/admin/bookings/{$id}/resolve", ['outcome' => 'split', 'refund_naira' => 20000, 'note' => 'Sleeves were wrong.'])
        ->assertUnprocessable(); // a split must leave something for the artisan
    $this->postJson("/api/admin/bookings/{$id}/resolve", ['outcome' => 'split', 'refund_naira' => 5000, 'note' => 'Sleeves were wrong; partial refund.'])
        ->assertOk();

    $b = Booking::find($id);
    expect($b->status)->toBe(Booking::COMPLETED)
        ->and($b->refunded_amount)->toBe(500_000)
        ->and($b->artisan_amount)->toBe(1_490_000)
        ->and(LedgerEntry::balance('escrow'))->toBe(0)
        ->and(LedgerEntry::balance('refunds'))->toBe(500_000)
        ->and(LedgerEntry::balance('platform_fees'))->toBe(10_000)
        ->and($b->payout->amount)->toBe(1_490_000);

    $this->postJson("/api/admin/bookings/{$id}/resolve", ['outcome' => 'release', 'note' => 'Deciding again by mistake.'])
        ->assertStatus(409);
});

it('lets staff refund in full or release to the artisan', function (string $outcome, string $status, int $refunds) {
    $id = moneyPaidBooking();
    $this->postJson("/api/bookings/{$id}/dispute", ['reason' => 'not_done', 'description' => 'He never started the job at all.'])->assertOk();

    $staff = User::factory()->create();
    $staff->forceFill(['role' => UserRole::Moderator])->save();
    Sanctum::actingAs($staff->fresh());
    $this->postJson("/api/admin/bookings/{$id}/resolve", ['outcome' => $outcome, 'note' => 'Checked the chat and photos from both sides.'])->assertOk();

    expect(Booking::find($id)->status)->toBe($status)
        ->and(LedgerEntry::balance('escrow'))->toBe(0)
        ->and(LedgerEntry::balance('refunds'))->toBe($refunds);
})->with([
    'refund' => ['refund', Booking::REFUNDED, 2_000_000],
    'release' => ['release', Booking::COMPLETED, 0],
]);

it('gives both sides a receipt once paid', function () {
    $id = moneyAcceptedBooking();
    $this->getJson("/api/bookings/{$id}/receipt")->assertNotFound(); // not paid yet

    $id = moneyPaidBooking();
    $this->getJson("/api/bookings/{$id}/receipt")
        ->assertOk()
        ->assertJsonPath('data.viewer', 'customer')
        ->assertJsonPath('data.paid', 20000)
        ->assertJsonPath('data.items.0.label', 'Sewing: 2 senators')
        ->assertJsonPath('data.fee', null);

    Sanctum::actingAs($this->maker);
    $this->getJson("/api/bookings/{$id}/receipt")
        ->assertJsonPath('data.viewer', 'artisan')
        ->assertJsonPath('data.fee', 100)
        ->assertJsonPath('data.artisanAmount', 19900);

    // Nobody else.
    Sanctum::actingAs(User::factory()->create()->fresh());
    $this->getJson("/api/bookings/{$id}/receipt")->assertNotFound();
});

it('puts a verify code on the receipt that anyone can check', function () {
    config(['rezlify.web_url' => 'https://rezlify.com']);
    $id = moneyPaidBooking();
    $receipt = $this->getJson("/api/bookings/{$id}/receipt")->assertOk()->json('data');
    $reference = Booking::find($id)->reference;

    expect($receipt['verifyCode'])->toStartWith($reference.'-')->toHaveLength(strlen($reference) + 9)
        ->and($receipt['verifyUrl'])->toBe('https://rezlify.com/verify/'.$receipt['verifyCode']);

    // A stranger who scans it, not signed in.
    app('auth')->forgetGuards();
    $this->getJson('/api/receipts/'.$receipt['verifyCode'])
        ->assertOk()
        ->assertJsonPath('data.reference', $reference)
        ->assertJsonPath('data.status', 'paid')
        ->assertJsonPath('data.paid', 20000)
        ->assertJsonPath('data.trade', 'Tailor / fashion designer')
        ->assertJsonPath('data.artisan.name', 'Kola Couture')
        ->assertJsonPath('data.customer', 'Tunde B.')
        ->assertJsonMissingPath('data.items')
        ->assertJsonMissingPath('data.fee');

    // Typed in lower case still works.
    $this->getJson('/api/receipts/'.strtolower($receipt['verifyCode']))->assertOk();
});

it('rejects made-up and edited receipt codes', function () {
    $id = moneyPaidBooking();
    $code = $this->getJson("/api/bookings/{$id}/receipt")->json('data.verifyCode');
    $reference = Booking::find($id)->reference;

    $last = substr($code, -1);
    $edited = substr($code, 0, -1).($last === 'A' ? 'B' : 'A');

    $this->getJson("/api/receipts/{$edited}")->assertNotFound()->assertJsonPath('message', 'This is not a real Rezlify receipt. Check the code and try again.');
    $this->getJson("/api/receipts/{$reference}-AAAAAAAA")->assertNotFound();
    $this->getJson("/api/receipts/{$reference}")->assertNotFound();
});

it('does not verify a booking that was never paid', function () {
    $id = moneyAcceptedBooking();
    $code = \App\Support\ReceiptCode::forBooking(Booking::find($id));

    $this->getJson("/api/receipts/{$code}")->assertNotFound();
});
