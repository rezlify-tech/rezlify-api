<?php

use App\Enums\ListingStatus;
use App\Models\Listing;
use App\Models\PropertyFeePayment;
use App\Models\Setting;
use App\Models\User;
use App\Services\Payments\PropertyFeePayments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');
    Notification::fake();
});

function prAd(array $more = []): array
{
    $state = \App\Models\State::query()->firstOrCreate(['slug' => 'ondo'], ['name' => 'Ondo']);
    \App\Models\City::query()->firstOrCreate(['state_id' => $state->id, 'slug' => 'akure'], ['name' => 'Akure']);

    return array_merge([
        'category' => 'house-rent', 'title' => 'Two bedroom flat for rent', 'description' => 'A clean flat near the south gate with steady water.',
        'price' => '450000', 'state' => 'ondo', 'city' => 'Akure',
        'specs' => ['property_type' => '2 bedroom flat', 'bedrooms' => '2', 'landmark' => 'Near FUTA', 'poster' => 'Agent', 'agency_fee' => '45000', 'caution_fee' => '50000'],
        'photos' => [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.jpg'), UploadedFile::fake()->image('c.jpg')],
    ], $more);
}

test('a property posts free, adds up its costs and takes no payment', function () {
    $me = User::factory()->create(['email_verified_at' => now()]);

    $this->actingAs($me, 'sanctum')->post('/api/listings', prAd(), ['Accept' => 'application/json'])->assertCreated()
        ->assertJsonPath('data.priceUnit', 'year')->assertJsonPath('data.totalCost', 54500000)
        ->assertJsonPath('data.canBuyNow', false)->assertJsonPath('data.feeDue', null);

    $this->getJson('/api/listings?category=house-rent&max_total=600000')->assertJsonCount(1, 'data');
    $this->getJson('/api/listings?category=house-rent&max_total=500000')->assertJsonCount(0, 'data');
    $this->actingAs($me, 'sanctum')->post('/api/listings', prAd(['photos' => [UploadedFile::fake()->image('a.jpg')]]), ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonValidationErrors('photos');
});

test('with a fee set, the ad stays unseen until Paystack confirms the money', function () {
    config(['services.paystack.secret_key' => 'sk_test_x']);
    Setting::set('property_upload_fee_naira', 500);
    Http::preventStrayRequests();
    $me = User::factory()->create(['email_verified_at' => now()]);

    $id = $this->actingAs($me, 'sanctum')->post('/api/listings', prAd(), ['Accept' => 'application/json'])
        ->assertCreated()->assertJsonPath('data.feeDue', 500)->assertJsonPath('data.status', 'draft')->json('data.id');
    $this->getJson('/api/listings?category=house-rent')->assertJsonCount(0, 'data');

    Http::fake([
        '*/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/abc']]),
        '*/transaction/verify/*' => Http::response(['status' => true, 'data' => ['status' => 'success', 'amount' => 50000, 'currency' => 'NGN', 'fees' => 750]]),
    ]);
    $this->postJson("/api/me/listings/{$id}/fee")->assertOk()->assertJsonPath('data.paid', false);
    $payment = PropertyFeePayment::query()->sole();
    app(PropertyFeePayments::class)->sync($payment);
    app(PropertyFeePayments::class)->sync($payment->fresh());

    $listing = Listing::query()->findOrFail($id);
    expect($listing->fee_due)->toBeNull()->and($listing->status)->not->toBe(ListingStatus::Draft);
});

test('an old property is asked about, hidden without an answer, and comes back when confirmed', function () {
    $me = User::factory()->create(['email_verified_at' => now()]);
    $id = $this->actingAs($me, 'sanctum')->post('/api/listings', prAd(), ['Accept' => 'application/json'])->assertCreated()->json('data.id');
    Listing::query()->whereKey($id)->update(['status' => ListingStatus::Active, 'published_at' => now()]);

    $this->travel(61)->days();
    $this->artisan('property:check')->assertSuccessful();
    expect(Listing::query()->findOrFail($id)->asked_at)->not->toBeNull();

    $this->travel(6)->days();
    $this->artisan('property:check')->assertSuccessful();
    expect(Listing::query()->findOrFail($id)->status)->toBe(ListingStatus::Paused);

    $this->postJson("/api/me/listings/{$id}/still-available")->assertOk()->assertJsonPath('data.status', 'active');
});
