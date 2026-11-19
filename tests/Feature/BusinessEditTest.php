<?php

use App\Enums\ShopStatus;
use App\Enums\UserRole;
use App\Models\City;
use App\Models\Shop;
use App\Models\ShopChange;
use App\Models\State;
use App\Models\User;
use App\Notifications\RezlifyEmail;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(StateCitySeeder::class);
    Notification::fake();
    Storage::fake('public');
    Storage::fake('local');
    config(['rezlify.listings.disk' => 'public']);

    $ondo = State::where('slug', 'ondo')->first();
    $this->shop = new Shop([
        'name' => 'Ade Shoes',
        'description' => 'Men and women shoes, sandals and slippers. Original and quality.',
        'categories' => ['fashion-beauty'],
        'state_id' => $ondo->id,
        'city_id' => City::where('state_id', $ondo->id)->where('slug', 'akure')->value('id'),
        'address' => '12 Oba Adesida Road, Akure',
        'latitude' => 7.2526,
        'longitude' => 5.1931,
    ]);
    $this->shop->user_id = User::factory()->create()->id;
    $this->shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    foreach (range(0, 3) as $i) {
        $this->shop->photos()->create(['path' => "shops/x/{$i}.webp", 'is_cover' => $i === 0, 'is_storefront' => $i === 1, 'sort_order' => $i]);
    }

    // Reloaded so every column is present, like a real signed-in user (strict mode checks this).
    $this->owner = $this->shop->user->fresh();
    $this->staff = User::factory()->create()->fresh();
    $this->staff->forceFill(['role' => UserRole::Moderator])->save();
    Sanctum::actingAs($this->owner);
});

it('saves small changes straight away', function () {
    $this->patchJson('/api/me/business', [
        'description' => 'Shoes, sandals and slippers. We also mend and polish shoes while you wait.',
        'opening_hours' => 'Mon – Sat, 8am – 7pm',
        'landmark' => 'Opposite First Bank',
        // A small fix to the pin (about 100 m).
        'latitude' => 7.2535,
        'longitude' => 5.1931,
    ])->assertOk()->assertJsonPath('data.openingHours', 'Mon – Sat, 8am – 7pm');

    $shop = $this->shop->fresh();
    expect($shop->landmark)->toBe('Opposite First Bank')
        ->and($shop->latitude)->toBe(7.2535)
        ->and($shop->description)->toContain('mend and polish');
    expect(ShopChange::count())->toBe(0);
});

it('treats a big pin move as a new location', function () {
    $this->patchJson('/api/me/business', ['latitude' => 7.3, 'longitude' => 5.25])->assertJsonValidationErrors(['latitude']);
    expect($this->shop->fresh()->latitude)->toBe(7.2526);
});

it('only lets businesses with services change how they work', function () {
    $this->patchJson('/api/me/business', ['service_modes' => ['walk_in']])->assertJsonValidationErrors(['service_modes']);

    $this->shop->forceFill(['trade' => 'shoemaker', 'service_modes' => ['walk_in'], 'services_status' => 'active'])->save();
    $this->patchJson('/api/me/business', ['service_modes' => ['walk_in', 'home']])->assertJsonValidationErrors(['travel_km']);
    $this->patchJson('/api/me/business', ['service_modes' => ['walk_in', 'home'], 'travel_km' => 10, 'years_experience' => 9])->assertOk();

    expect($this->shop->fresh())->service_modes->toBe(['home', 'walk_in'])->travel_km->toBe(10)->years_experience->toBe(9);
});

it('adds and removes photos, and changes the cover, straight away', function () {
    $this->post('/api/me/business/photos', ['photos' => [UploadedFile::fake()->image('new.jpg')]], ['Accept' => 'application/json'])->assertOk();
    expect($this->shop->photos()->count())->toBe(5);

    $storefront = $this->shop->photos()->where('is_storefront', true)->first();
    $cover = $this->shop->photos()->where('is_cover', true)->first();
    $other = $this->shop->photos()->where('is_cover', false)->where('is_storefront', false)->first();

    $this->deleteJson("/api/me/business/photos/{$storefront->id}")->assertUnprocessable();
    $this->postJson("/api/me/business/photos/{$other->id}/cover")->assertOk();
    expect($cover->fresh()->is_cover)->toBeFalse()->and($other->fresh()->is_cover)->toBeTrue();

    $this->deleteJson("/api/me/business/photos/{$other->id}")->assertOk();
    // The cover moved to another photo.
    expect($this->shop->photos()->where('is_cover', true)->count())->toBe(1);

    // Keeps at least 3.
    $this->deleteJson("/api/me/business/photos/{$cover->id}")->assertOk();
    $last = $this->shop->photos()->where('is_storefront', false)->first();
    $this->deleteJson("/api/me/business/photos/{$last->id}")->assertUnprocessable();
});

it('sends bigger changes to staff, keeping the old details until approved', function () {
    $newFront = $this->shop->photos()->where('is_storefront', false)->first();

    $this->postJson('/api/me/business/changes', ['name' => 'Ade Shoes Akure'])->assertCreated()
        ->assertJsonPath('data.pendingChanges.items.0.field', 'name')
        ->assertJsonPath('data.pendingChanges.items.0.to', 'Ade Shoes Akure');
    // A second request joins the first.
    $this->postJson('/api/me/business/changes', [
        'state' => 'ondo', 'city' => 'Oba-Ile', 'address' => '3 Airport Road, Oba-Ile',
        'storefront_photo_id' => $newFront->id,
    ])->assertCreated();

    expect(ShopChange::where('status', 'pending')->count())->toBe(1);
    expect($this->shop->fresh()->name)->toBe('Ade Shoes'); // not yet
    $this->getJson('/api/shops/ade-shoes')->assertJsonPath('shop.name', 'Ade Shoes');

    Sanctum::actingAs($this->staff);
    $res = $this->getJson('/api/admin/businesses?status=changes')->assertOk()->assertJsonPath('meta.counts.changes', 1);
    expect(collect($res->json('data.0.pendingChanges.items'))->pluck('field')->all())->toBe(['name', 'location', 'storefront']);

    $this->postJson("/api/admin/businesses/{$this->shop->id}/changes/approve")->assertOk();
    Notification::assertSentTo($this->owner, RezlifyEmail::class, fn ($n) => $n->kind === 'business_changes_approved');

    $shop = $this->shop->fresh();
    expect($shop->name)->toBe('Ade Shoes Akure')
        ->and($shop->slug)->toBe('ade-shoes')             // links keep working
        ->and($shop->city->name)->toBe('Oba-Ile')
        ->and($shop->latitude)->toBeNull()                 // the old pin doesn't belong to the new place
        ->and($newFront->fresh()->is_storefront)->toBeTrue();
    expect($shop->photos()->where('is_storefront', true)->count())->toBe(1);
});

it('lets staff reject changes with a reason, and the owner withdraw them', function () {
    $this->postJson('/api/me/business/changes', ['name' => 'Best Shoes In Nigeria'])->assertCreated();

    Sanctum::actingAs($this->staff);
    $this->postJson("/api/admin/businesses/{$this->shop->id}/changes/reject")->assertJsonValidationErrors(['reason']);
    $this->postJson("/api/admin/businesses/{$this->shop->id}/changes/reject", ['reason' => 'Please use your real business name.'])->assertOk();
    expect($this->shop->fresh()->name)->toBe('Ade Shoes');
    Notification::assertSentTo($this->owner, RezlifyEmail::class, fn ($n) => $n->kind === 'business_changes_rejected');

    Sanctum::actingAs($this->owner);
    $this->getJson('/api/me/business')->assertJsonPath('data.shop.changesRejected.reason', 'Please use your real business name.');

    $this->postJson('/api/me/business/changes', ['name' => 'Ade Shoes Akure'])->assertCreated();
    $this->deleteJson('/api/me/business/changes')->assertOk()->assertJsonPath('data.pendingChanges', null);
    $this->deleteJson('/api/me/business/changes')->assertNotFound();
});

it('checks the changes', function () {
    Shop::forceCreate([
        'user_id' => User::factory()->create()->id, 'name' => 'Taken Name', 'status' => ShopStatus::Active,
        'state_id' => $this->shop->state_id, 'address' => 'x', 'slug' => 'taken-name',
    ]);

    $this->postJson('/api/me/business/changes', ['name' => 'taken name'])->assertJsonValidationErrors(['name']);
    $this->postJson('/api/me/business/changes', ['state' => 'ondo', 'city' => 'Ikeja', 'address' => '3 Airport Road'])->assertJsonValidationErrors(['city']);
    $this->postJson('/api/me/business/changes', ['trade' => 'barber'])->assertJsonValidationErrors(['trade']); // no services yet
    $this->postJson('/api/me/business/changes', ['cac_number' => 'RC 1234567'])->assertJsonValidationErrors(['cac_document']);
    $this->postJson('/api/me/business/changes', ['name' => 'Ade Shoes'])->assertUnprocessable(); // nothing changed

    expect(ShopChange::count())->toBe(0);
});

it('only lets approved businesses edit', function () {
    $this->shop->forceFill(['status' => ShopStatus::Suspended])->save();
    $this->patchJson('/api/me/business', ['opening_hours' => 'Always'])->assertStatus(409);
    $this->postJson('/api/me/business/changes', ['name' => 'Ade Shoes Akure'])->assertStatus(409);

    Sanctum::actingAs(User::factory()->create()->fresh());
    $this->patchJson('/api/me/business', ['opening_hours' => 'Always'])->assertStatus(409);
});
