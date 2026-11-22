<?php

use App\Enums\ShopStatus;
use App\Models\Booking;
use App\Models\City;
use App\Models\PayoutAccount;
use App\Models\ServicePackage;
use App\Models\Shop;
use App\Models\State;
use App\Models\User;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** An approved designer who can be paid. Pass the ways they work. */
function packageDesigner(array $modes = ['online']): Shop
{
    $state = State::where('slug', 'lagos')->first() ?? State::first();
    $owner = User::factory()->create(['name' => 'Ada Okafor']);
    $owner->forceFill(['verified_at' => now()])->save();
    $account = new PayoutAccount([
        'bank_code' => '090110',
        'bank_name' => 'VFD Microfinance Bank',
        'account_number' => '1012345672',
        'account_name' => 'ADA OKAFOR',
        'is_default' => true,
    ]);
    $account->user_id = $owner->id;
    $account->forceFill(['verified_at' => now()])->save();

    $shop = new Shop([
        'name' => 'Ada Designs',
        'description' => 'Logos, flyers and brand kits for small businesses.',
        'kind' => 'professional',
        'trade' => 'graphic-designer',
        'extra_trades' => ['ai-video-creator'],
        'service_modes' => $modes,
        'state_id' => $state->id,
        'city_id' => City::where('state_id', $state->id)->value('id'),
        'address' => '12 Allen Avenue, Ikeja',
    ]);
    $shop->user_id = $owner->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now(), 'services_status' => 'active'])->save();

    return $shop;
}

function packageFields(array $override = []): array
{
    return array_merge([
        'trade' => 'graphic-designer',
        'title' => 'Logo starter',
        'description' => 'A simple, modern logo for your small business, ready for print and social media.',
        'includes' => ['2 logo ideas to choose from', 'PNG and SVG files'],
        'price' => 25000,
        'delivery_days' => 3,
        'revisions' => 2,
    ], $override);
}

beforeEach(function () {
    config(['rezlify.payments.provider' => 'fake', 'rezlify.payments.fake_transfers_fail' => false]);
    $this->seed(StateCitySeeder::class);
    Notification::fake();

    $this->shop = packageDesigner();
    $this->designer = $this->shop->user->fresh();
    $this->customer = User::factory()->create(['name' => 'Bisi Bello'])->fresh();
});

it('lets a business that works online add packages, and shows them on its page', function () {
    Sanctum::actingAs($this->designer);
    $this->postJson('/api/me/packages', packageFields())->assertCreated()->assertJsonPath('data.price', 25000);
    $this->postJson('/api/me/packages', packageFields(['trade' => 'ai-video-creator', 'title' => '30-second AI ad', 'price' => 15000, 'delivery_days' => 2, 'revisions' => 1]))->assertCreated();
    $this->postJson('/api/me/packages', packageFields(['trade' => 'plumber']))->assertJsonValidationErrors('trade');
    $this->postJson('/api/me/packages', packageFields(['price' => 100]))->assertJsonValidationErrors('price');

    $this->getJson("/api/shops/{$this->shop->slug}/packages")->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.title', 'Logo starter')
        ->assertJsonPath('data.1.trade.name', 'AI video creator');
    $this->getJson("/api/shops/{$this->shop->slug}")->assertOk()->assertJsonCount(2, 'data.shop.packages');

    // Hidden ones stay off the page.
    $id = ServicePackage::where('title', 'Logo starter')->value('id');
    $this->patchJson("/api/me/packages/{$id}", packageFields(['active' => false]))->assertOk();
    $this->getJson("/api/shops/{$this->shop->slug}/packages")->assertJsonCount(1, 'data');
});

it('does not let a business that only works in person add packages', function () {
    $this->shop->forceFill(['service_modes' => ['walk_in']])->save();
    Sanctum::actingAs($this->designer);
    $this->getJson('/api/me/packages')->assertOk()->assertJsonPath('canSell', false);
    $this->postJson('/api/me/packages', packageFields())->assertStatus(422);
});

it('turns a purchase into a quoted booking with the package as the terms', function () {
    Sanctum::actingAs($this->designer);
    $id = $this->postJson('/api/me/packages', packageFields())->json('data.id');

    Sanctum::actingAs($this->customer);
    $this->postJson("/api/packages/{$id}/buy", ['note' => 'Sweet Crumbs bakery, warm browns, simple and friendly.'])->assertCreated()
        ->assertJsonPath('data.status', 'quoted')
        ->assertJsonPath('data.fromPackage', true)
        ->assertJsonPath('data.invoice.total', 25000)
        ->assertJsonPath('data.terms.deliverables.0', '2 logo ideas to choose from')
        ->assertJsonPath('data.terms.revisions', 2)
        ->assertJsonPath('data.can.pay', true);

    $booking = Booking::first();

    // Paying agrees to the terms; the 3 days count from the day it's paid.
    $this->travel(2)->days();
    $this->postJson("/api/bookings/{$booking->id}/pay", ['accept_terms' => true])->assertOk();
    $this->postJson("/api/bookings/{$booking->id}/simulate-payment")->assertOk()
        ->assertJsonPath('data.status', 'paid')
        ->assertJsonPath('data.terms.dueOn', now('Africa/Lagos')->startOfDay()->addDays(3)->toDateString());
});

it('does not sell your own package to you, or a hidden one', function () {
    Sanctum::actingAs($this->designer);
    $id = $this->postJson('/api/me/packages', packageFields())->json('data.id');
    $this->postJson("/api/packages/{$id}/buy", ['note' => 'Testing my own package here.'])->assertStatus(422);

    $this->patchJson("/api/me/packages/{$id}", packageFields(['active' => false]))->assertOk();
    Sanctum::actingAs($this->customer);
    $this->postJson("/api/packages/{$id}/buy", ['note' => 'Sweet Crumbs bakery, warm browns.'])->assertNotFound();
});

it('closes package orders nobody paid for', function () {
    Sanctum::actingAs($this->designer);
    $id = $this->postJson('/api/me/packages', packageFields())->json('data.id');
    Sanctum::actingAs($this->customer);
    $this->postJson("/api/packages/{$id}/buy", ['note' => 'Sweet Crumbs bakery, warm browns.'])->assertCreated();

    $this->travel(Booking::UNPAID_PACKAGE_DAYS + 1)->days();
    $this->artisan('bookings:expire')->assertSuccessful();
    expect(Booking::first()->status)->toBe('cancelled');
});
