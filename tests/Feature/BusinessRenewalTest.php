<?php

use App\Enums\ListingStatus;
use App\Enums\ShopStatus;
use App\Enums\UserRole;
use App\Models\Listing;
use App\Models\Setting;
use App\Models\Shop;
use App\Models\ShopRenewal;
use App\Models\State;
use App\Models\User;
use App\Notifications\RezlifyEmail;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DemoListingSeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** An approved business whose time ends $days from now (negative = already ended). */
function businessEndingIn(User $owner, int $days): Shop
{
    $shop = new Shop([
        'name' => 'Ade Gadgets',
        'description' => 'Phones and accessories.',
        'categories' => ['phones-tablets'],
        'state_id' => State::where('slug', 'ondo')->value('id'),
        'address' => '12 Oba Adesida Road',
    ]);
    $shop->user_id = $owner->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()->subMonths(6), 'subscription_ends_at' => now()->addDays($days)])->save();
    Listing::where('user_id', $owner->id)->update(['shop_id' => $shop->id]);

    return $shop;
}

beforeEach(function () {
    $this->seed([StateCitySeeder::class, CategorySeeder::class, DemoListingSeeder::class]);
    Notification::fake();
    Setting::set('business_subscriptions', 'on'); // paid business accounts (off by default for now)
    Setting::set('business_grace_days', 7);
    Setting::set('business_fee_naira', 10000);
    Setting::set('business_period_months', 6);
    config(['rezlify.business_bank' => ['name' => 'Moniepoint', 'account_number' => '1234567890', 'account_name' => 'Rezlify Ltd']]);

    $this->owner = Listing::where('title', 'like', 'iPhone 13%')->first()->user;
    $this->ad = Listing::where('user_id', $this->owner->id)->where('status', ListingStatus::Active)->first();
    $this->admin = User::factory()->create();
    $this->admin->forceFill(['role' => UserRole::Admin])->save();
});

it('keeps ads up during the grace days, then hides them until renewal', function () {
    $shop = businessEndingIn($this->owner, -3); // ended 3 days ago: still in grace

    $this->getJson("/api/listings/{$this->ad->id}")->assertOk()->assertJsonPath('data.shop.slug', $shop->slug);
    $this->getJson('/api/shops/'.$shop->slug)->assertOk();

    $shop->forceFill(['subscription_ends_at' => now()->subDays(8)])->save(); // grace over

    $ids = collect($this->getJson("/api/users/{$this->owner->id}")->json('data'))->pluck('id');
    expect($ids)->not->toContain($this->ad->id);
    $this->getJson("/api/listings/{$this->ad->id}")->assertNotFound();
    $this->getJson('/api/shops/'.$shop->slug)->assertNotFound();

    // The owner can still see their own ad.
    Sanctum::actingAs($this->owner);
    $this->getJson("/api/listings/{$this->ad->id}")->assertOk();
});

it('shows the owner where they stand and how to pay', function () {
    $shop = businessEndingIn($this->owner, 5);
    Sanctum::actingAs($this->owner);

    $this->getJson('/api/me/business')->assertOk()
        ->assertJsonPath('data.shop.subscription.state', 'ending')
        ->assertJsonPath('data.shop.subscription.daysLeft', 5)
        ->assertJsonPath('data.shop.subscription.isFreePeriod', true)
        ->assertJsonPath('data.shop.subscription.renewal.feeNaira', 10000)
        ->assertJsonPath('data.shop.subscription.renewal.reference', $shop->paymentReference())
        ->assertJsonPath('data.shop.subscription.renewal.bank.accountNumber', '1234567890');
});

it('lets the owner say they have paid, once, and tells the admins', function () {
    businessEndingIn($this->owner, 2);
    Sanctum::actingAs($this->owner);

    $this->postJson('/api/me/business/renewal', ['payer_name' => 'Tunde Bakare'])->assertCreated()
        ->assertJsonPath('data.subscription.pendingRequest.payerName', 'Tunde Bakare');
    Notification::assertSentOnDemand(RezlifyEmail::class, fn ($n) => $n->kind === 'business_renewal_requested_admin');

    $this->postJson('/api/me/business/renewal')->assertStatus(409);
});

it('renews from the end date, or from today if it already ended, and shows the ads again', function () {
    $shop = businessEndingIn($this->owner, 10);
    $end = $shop->subscription_ends_at;
    Sanctum::actingAs($this->admin);

    $this->postJson("/api/admin/businesses/{$shop->id}/renew")->assertOk();
    expect($shop->fresh()->subscription_ends_at->toDateString())->toBe($end->copy()->addMonths(6)->toDateString())
        ->and(ShopRenewal::where('shop_id', $shop->id)->where('status', 'confirmed')->count())->toBe(1);
    Notification::assertSentTo($this->owner, RezlifyEmail::class, fn ($n) => $n->kind === 'business_renewed');

    // Lapsed, with a pending "I've paid": renewing uses that request and starts from today.
    $shop->forceFill(['subscription_ends_at' => now()->subDays(20)])->save();
    $shop->renewals()->create(['status' => ShopRenewal::REQUESTED, 'amount_naira' => 10000, 'months' => 6]);
    $this->getJson("/api/listings/{$this->ad->id}")->assertOk(); // staff can still open it

    $this->postJson("/api/admin/businesses/{$shop->id}/renew")->assertOk()
        ->assertJsonPath('data.subscription.state', 'active')
        ->assertJsonPath('data.subscription.pendingRequest', null);
    expect($shop->fresh()->subscription_ends_at->toDateString())->toBe(now()->addMonths(6)->toDateString())
        ->and(ShopRenewal::where('shop_id', $shop->id)->where('status', 'requested')->count())->toBe(0);

    $ids = collect($this->getJson("/api/users/{$this->owner->id}")->json('data'))->pluck('id');
    expect($ids)->toContain($this->ad->id);
});

it('lets only admins confirm or decline payments', function () {
    $shop = businessEndingIn($this->owner, 1);
    $shop->renewals()->create(['status' => ShopRenewal::REQUESTED, 'amount_naira' => 10000, 'months' => 6]);

    $mod = User::factory()->create();
    $mod->forceFill(['role' => UserRole::Moderator])->save();
    Sanctum::actingAs($mod);
    $this->postJson("/api/admin/businesses/{$shop->id}/renew")->assertForbidden();
    $this->getJson('/api/admin/businesses?status=renewals')->assertOk()->assertJsonPath('meta.counts.renewals', 1);

    Sanctum::actingAs($this->admin);
    $this->postJson("/api/admin/businesses/{$shop->id}/renewal/decline", ['reason' => 'No transfer with your reference arrived.'])->assertOk()
        ->assertJsonPath('data.subscription.lastDeclined.reason', 'No transfer with your reference arrived.');
    Notification::assertSentTo($this->owner, RezlifyEmail::class, fn ($n) => $n->kind === 'business_renewal_declined');
});

it('sends each reminder once', function () {
    $shop = businessEndingIn($this->owner, 3);

    $this->artisan('businesses:remind')->assertSuccessful();
    $this->artisan('businesses:remind')->assertSuccessful();
    Notification::assertSentToTimes($this->owner, RezlifyEmail::class, 1);
    Notification::assertSentTo($this->owner, RezlifyEmail::class, fn ($n) => $n->kind === 'business_reminder_3');

    $shop->forceFill(['subscription_ends_at' => now()->subDays(8)])->save();
    $this->artisan('businesses:remind')->assertSuccessful();
    Notification::assertSentTo($this->owner, RezlifyEmail::class, fn ($n) => $n->kind === 'business_reminder_hidden');
});

it('keeps business accounts free while paid accounts are off, and starts the free months when turned on', function () {
    Setting::set('business_subscriptions', 'off');
    Setting::set('business_trial_months', 6);
    $shop = businessEndingIn($this->owner, -60); // long past its end date

    // Off: nothing lapses, nobody sees an end date, there's nothing to renew or remind about.
    $this->getJson("/api/shops/{$shop->slug}")->assertOk();
    $this->getJson("/api/listings/{$this->ad->id}")->assertOk();
    Sanctum::actingAs($this->owner);
    $this->getJson('/api/me/business')
        ->assertJsonPath('data.shop.subscription', null)
        ->assertJsonPath('data.pricing.subscriptionsOn', false);
    $this->postJson('/api/me/business/renewal', [])->assertNotFound();
    $this->artisan('businesses:remind')->assertSuccessful();
    Notification::assertNothingSent();

    // An admin turns paid accounts on: every business gets the free months from today.
    Sanctum::actingAs($this->admin->fresh());
    $this->patchJson('/api/admin/settings', ['business_subscriptions' => 'on'])->assertOk();
    expect($shop->fresh()->subscription_ends_at->isSameDay(now()->addMonths(6)))->toBeTrue();

    Sanctum::actingAs($this->owner);
    $this->getJson('/api/me/business')->assertJsonPath('data.shop.subscription.state', 'active');
});
