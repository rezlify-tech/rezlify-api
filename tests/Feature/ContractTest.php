<?php

use App\Enums\ShopStatus;
use App\Models\Booking;
use App\Models\City;
use App\Models\PayoutAccount;
use App\Models\Shop;
use App\Models\State;
use App\Models\User;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** An approved graphic designer who works online and can be paid. */
function contractDesigner(): Shop
{
    $lagos = State::where('slug', 'lagos')->first() ?? State::first();
    $owner = User::factory()->create(['name' => 'Ada Okafor']);
    $owner->forceFill(['verified_at' => now()])->save();
    $account = new PayoutAccount([
        'bank_code' => '090110',
        'bank_name' => 'VFD Microfinance Bank',
        'account_number' => '1012345670',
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
        'service_modes' => ['online'],
        'state_id' => $lagos->id,
        'city_id' => City::where('state_id', $lagos->id)->value('id'),
        'address' => '12 Allen Avenue, Ikeja',
    ]);
    $shop->user_id = $owner->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now(), 'services_status' => 'active'])->save();

    return $shop;
}

/** The customer books the designer and the designer accepts. */
function contractAcceptedBooking(): string
{
    Sanctum::actingAs(test()->customer);
    $id = test()->post('/api/shops/'.test()->shop->slug.'/bookings', [
        'trade' => 'graphic-designer',
        'mode' => 'online',
        'when' => now('Africa/Lagos')->addDays(14)->format('Y-m-d'),
        'note' => 'A logo and flyer for my new bakery, warm colours, simple and modern.',
        'details' => ['budget' => '₦20,000 – ₦50,000'],
    ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

    Sanctum::actingAs(test()->designer);
    test()->postJson("/api/bookings/{$id}/accept", ['reply' => 'Happy to help.'])->assertOk();

    return $id;
}

function contractTerms(array $override = []): array
{
    return array_merge([
        'scope' => 'A logo and one A5 flyer for Sweet Crumbs bakery, in warm colours.',
        'deliverables' => ['Logo in PNG and SVG', 'A5 flyer, print-ready PDF'],
        'due_on' => now('Africa/Lagos')->addDays(10)->format('Y-m-d'),
        'revisions' => 2,
        'excluded' => 'Printing is not included.',
    ], $override);
}

beforeEach(function () {
    config(['rezlify.payments.provider' => 'fake', 'rezlify.payments.fake_transfers_fail' => false]);
    $this->seed(StateCitySeeder::class);
    Notification::fake();
    Storage::fake('public');
    config(['rezlify.listings.disk' => 'public']);

    $this->shop = contractDesigner();
    $this->designer = $this->shop->user->fresh();
    $this->customer = User::factory()->create(['name' => 'Bisi Bello'])->fresh();
});

it('needs terms on a professional\'s quote', function () {
    $id = contractAcceptedBooking();

    $this->postJson("/api/bookings/{$id}/invoice", ['items' => [['label' => 'Logo and flyer', 'amount' => 40000]]])
        ->assertJsonValidationErrors('terms');

    $this->postJson("/api/bookings/{$id}/invoice", [
        'items' => [['label' => 'Logo and flyer', 'amount' => 40000]],
        'terms' => contractTerms(['deliverables' => []]),
    ])->assertJsonValidationErrors('terms.deliverables');

    $this->postJson("/api/bookings/{$id}/invoice", [
        'items' => [['label' => 'Logo and flyer', 'amount' => 40000]],
        'terms' => contractTerms(['due_on' => now('Africa/Lagos')->subDay()->format('Y-m-d')]),
    ])->assertJsonValidationErrors('terms.due_on');

    $this->postJson("/api/bookings/{$id}/invoice", [
        'items' => [['label' => 'Logo and flyer', 'amount' => 40000]],
        'terms' => contractTerms(),
    ])->assertOk()
        ->assertJsonPath('data.status', 'quoted')
        ->assertJsonPath('data.terms.deliverables.0', 'Logo in PNG and SVG')
        ->assertJsonPath('data.terms.revisions', 2)
        ->assertJsonPath('data.terms.acceptedAt', null)
        ->assertJsonPath('data.termsRequired', true);
});

it('asks the customer to agree to the terms before paying, and keeps when they did', function () {
    $id = contractAcceptedBooking();
    $this->postJson("/api/bookings/{$id}/invoice", ['items' => [['label' => 'Logo and flyer', 'amount' => 40000]], 'terms' => contractTerms()])->assertOk();

    Sanctum::actingAs($this->customer);
    $this->postJson("/api/bookings/{$id}/pay")->assertStatus(422);
    expect(Booking::find($id)->terms_accepted_at)->toBeNull();

    $this->postJson("/api/bookings/{$id}/pay", ['accept_terms' => true])->assertOk();
    expect(Booking::find($id)->terms_accepted_at)->not->toBeNull();

    // No agreement until the money is in.
    $this->getJson("/api/bookings/{$id}/contract")->assertNotFound();

    $this->postJson("/api/bookings/{$id}/simulate-payment")->assertOk()->assertJsonPath('data.can.contract', true);
});

it('gives both sides the agreement once paid, and only the provider sees the fee', function () {
    $id = contractAcceptedBooking();
    $this->postJson("/api/bookings/{$id}/invoice", ['items' => [['label' => 'Logo and flyer', 'amount' => 40000]], 'terms' => contractTerms()])->assertOk();
    Sanctum::actingAs($this->customer);
    $this->postJson("/api/bookings/{$id}/pay", ['accept_terms' => true])->assertOk();
    $this->postJson("/api/bookings/{$id}/simulate-payment")->assertOk();

    $this->getJson("/api/bookings/{$id}/contract")->assertOk()
        ->assertJsonPath('data.viewer', 'customer')
        ->assertJsonPath('data.provider.business', 'Ada Designs')
        ->assertJsonPath('data.customer.name', 'Bisi Bello')
        ->assertJsonPath('data.terms.scope', 'A logo and one A5 flyer for Sweet Crumbs bakery, in warm colours.')
        ->assertJsonPath('data.total', 40000)
        ->assertJsonPath('data.fee', null);

    Sanctum::actingAs($this->designer);
    $this->getJson("/api/bookings/{$id}/contract")->assertOk()
        ->assertJsonPath('data.viewer', 'provider')
        ->assertJsonPath('data.fee', 100);

    // Nobody else.
    Sanctum::actingAs(User::factory()->create());
    $this->getJson("/api/bookings/{$id}/contract")->assertNotFound();
});

it('needs the terms agreeing again after a new quote', function () {
    $id = contractAcceptedBooking();
    $this->postJson("/api/bookings/{$id}/invoice", ['items' => [['label' => 'Logo and flyer', 'amount' => 40000]], 'terms' => contractTerms()])->assertOk();
    Sanctum::actingAs($this->customer);
    $this->postJson("/api/bookings/{$id}/pay", ['accept_terms' => true])->assertOk();

    Sanctum::actingAs($this->designer);
    $this->postJson("/api/bookings/{$id}/invoice", ['items' => [['label' => 'Logo, flyer and banner', 'amount' => 55000]], 'terms' => contractTerms(['revisions' => 3])])->assertOk();
    expect(Booking::find($id)->terms_accepted_at)->toBeNull();

    Sanctum::actingAs($this->customer);
    $this->postJson("/api/bookings/{$id}/pay")->assertStatus(422);
});

it('shows when the work is late', function () {
    $id = contractAcceptedBooking();
    $this->postJson("/api/bookings/{$id}/invoice", ['items' => [['label' => 'Logo and flyer', 'amount' => 40000]], 'terms' => contractTerms(['due_on' => now('Africa/Lagos')->addDays(2)->format('Y-m-d')])])->assertOk();
    Sanctum::actingAs($this->customer);
    $this->postJson("/api/bookings/{$id}/pay", ['accept_terms' => true])->assertOk();
    $this->postJson("/api/bookings/{$id}/simulate-payment")->assertOk()->assertJsonPath('data.terms.overdue', false);

    $this->travel(4)->days();
    $this->getJson("/api/bookings/{$id}")->assertOk()->assertJsonPath('data.terms.overdue', true);
});
