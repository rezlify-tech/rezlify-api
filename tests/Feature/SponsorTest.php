<?php

use App\Models\Listing;
use App\Models\Setting;
use App\Models\SponsorPackage;
use App\Models\SponsorPayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

function spdAd(User $user, array $more = []): Listing
{
    $state = App\Models\State::query()->firstOrCreate(['slug' => 'ondo'], ['name' => 'Ondo']);
    $city = App\Models\City::query()->firstOrCreate(['state_id' => $state->id, 'slug' => 'akure'], ['name' => 'Akure']);
    $category = App\Models\Category::query()->where('slug', 'land')->firstOrFail();
    $ad = new Listing;
    $ad->forceFill(array_merge([
        'user_id' => $user->id, 'category_id' => $category->id, 'state_id' => $state->id, 'city_id' => $city->id,
        'title' => 'A plot of land', 'slug' => 'a-plot-of-land', 'description' => 'A dry plot close to the express road.',
        'condition' => 'nigerian_used', 'price' => 100_000_00, 'quantity' => 1, 'status' => 'active', 'published_at' => now(),
    ], $more))->save();

    return $ad;
}

function spdPaystack(int $kobo): void
{
    config(['services.paystack.secret_key' => 'sk_test_x']);
    Http::preventStrayRequests();
    Http::fake([
        '*transaction/initialize*' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/abc', 'access_code' => 'abc']]),
        '*transaction/verify*' => Http::response(['status' => true, 'data' => ['status' => 'success', 'currency' => 'NGN', 'amount' => $kobo, 'fees' => 3000]]),
    ]);
}

it('adds the days once Paystack confirms, on top of days still running', function () {
    spdPaystack(200_000);
    $user = User::factory()->create(['email_verified_at' => now()]);
    $ad = spdAd($user);
    $week = SponsorPackage::where('days', 7)->firstOrFail();

    $this->actingAs($user)->getJson('/api/sponsor/packages')->assertOk()->assertJsonPath('data.open', true)->assertJsonCount(3, 'data.packages');
    $ref = $this->actingAs($user)->postJson("/api/me/listings/{$ad->id}/sponsor", ['package' => $week->id])->assertOk()->json('data.reference');
    expect($ad->refresh()->isBoosted())->toBeFalse();

    $this->actingAs($user)->postJson("/api/me/sponsor/{$ref}/check")->assertOk()->assertJsonPath('data.paid', true);
    $this->actingAs($user)->postJson("/api/me/sponsor/{$ref}/check")->assertOk();
    expect((int) round(now()->diffInDays($ad->refresh()->boosted_until)))->toBe(7);

    $ref2 = $this->actingAs($user)->postJson("/api/me/listings/{$ad->id}/sponsor", ['package' => $week->id])->json('data.reference');
    $this->actingAs($user)->postJson("/api/me/sponsor/{$ref2}/check")->assertOk();
    expect((int) round(now()->diffInDays($ad->refresh()->boosted_until)))->toBe(14);
    expect($this->actingAs($user)->getJson('/api/me/listings')->assertOk()->json('data.0.sponsoredUntil'))->not->toBeNull();
});

it('refuses another person\'s ad, an ad that is not live, and buying when switched off', function () {
    spdPaystack(200_000);
    $user = User::factory()->create(['email_verified_at' => now()]);
    $theirs = spdAd(User::factory()->create());
    $paused = spdAd($user, ['status' => 'paused']);
    $live = spdAd($user);
    $id = SponsorPackage::firstOrFail()->id;

    $this->actingAs($user)->postJson("/api/me/listings/{$theirs->id}/sponsor", ['package' => $id])->assertNotFound();
    $this->actingAs($user)->postJson("/api/me/listings/{$paused->id}/sponsor", ['package' => $id])->assertStatus(422);
    Setting::set('sponsor_ads', 'off');
    $this->actingAs($user)->postJson("/api/me/listings/{$live->id}/sponsor", ['package' => $id])->assertStatus(422);
    $this->getJson('/api/sponsor/packages')->assertJsonPath('data.open', false)->assertJsonCount(0, 'data.packages');
    expect(SponsorPayment::count())->toBe(0);
});

it('lets staff change packages, give free days and stop a sponsored ad', function () {
    spdPaystack(200_000);
    $seller = User::factory()->create();
    $ad = spdAd($seller);
    $admin = User::factory()->create()->fresh();
    $admin->forceFill(['role' => App\Enums\UserRole::Admin])->save();
    Laravel\Sanctum\Sanctum::actingAs($admin);

    $this->postJson('/api/admin/sponsor-packages', ['days' => 14, 'price' => 3500])->assertCreated();
    $this->postJson('/api/admin/sponsor-packages', ['days' => 14, 'price' => 100])->assertJsonValidationErrors('days');
    $id = SponsorPackage::where('days', 14)->value('id');
    $this->patchJson("/api/admin/sponsor-packages/{$id}", ['price' => 4000, 'active' => false])->assertOk()->assertJsonPath('data.price', 4000)->assertJsonPath('data.active', false);
    $this->deleteJson("/api/admin/sponsor-packages/{$id}")->assertOk();

    $this->postJson('/api/admin/sponsored', ['ad' => "https://rezlify.com/item/a-plot-of-land-{$ad->id}", 'days' => 5])->assertOk();
    $this->getJson('/api/admin/sponsored')->assertOk()->assertJsonPath('data.ads.0.id', $ad->id)->assertJsonPath('data.ads.0.paid', 0);
    $this->deleteJson("/api/admin/sponsored/{$ad->id}")->assertOk();
    expect($ad->refresh()->isBoosted())->toBeFalse();
});
