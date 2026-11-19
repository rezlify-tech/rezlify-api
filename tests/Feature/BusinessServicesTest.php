<?php

use App\Enums\ShopStatus;
use App\Enums\UserRole;
use App\Models\City;
use App\Models\Shop;
use App\Models\State;
use App\Models\User;
use App\Notifications\RezlifyEmail;
use Database\Seeders\CategorySeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([StateCitySeeder::class, CategorySeeder::class]);
    Notification::fake();

    $ondo = State::where('slug', 'ondo')->first();
    $this->shop = new Shop([
        'name' => 'Ade Shoes',
        'description' => 'Men and women shoes, sandals and slippers. Original and quality.',
        'categories' => ['fashion-beauty'],
        'state_id' => $ondo->id,
        'city_id' => City::where('state_id', $ondo->id)->where('slug', 'akure')->value('id'),
        'address' => '12 Oba Adesida Road, Akure',
    ]);
    $this->shop->user_id = User::factory()->create()->id;
    $this->shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();

    // Reloaded so every column is present, like a real signed-in user (strict mode checks this).
    $this->owner = $this->shop->user->fresh();
    $this->staff = User::factory()->create()->fresh();
    $this->staff->forceFill(['role' => UserRole::Moderator])->save();
});

/** What a shoe shop sends to also offer shoe repairs. */
function shoeServices(array $overrides = []): array
{
    return array_merge([
        'trade' => 'shoemaker',
        'extra_trades' => [],
        'service_modes' => ['walk_in', 'drop_off'],
        'years_experience' => 8,
    ], $overrides);
}

it('lets an approved shop add services, which wait for staff before showing', function () {
    Sanctum::actingAs($this->owner);
    $this->postJson('/api/me/business/services', shoeServices())->assertCreated()
        ->assertJsonPath('data.servicesStatus', 'pending')
        ->assertJsonPath('data.artisan.trade.slug', 'shoemaker')
        ->assertJsonPath('data.categories', ['fashion-beauty']); // still sells

    Notification::assertSentTo($this->owner, RezlifyEmail::class, fn ($n) => $n->kind === 'business_services_requested');

    // Not among artisans, and not bookable, until checked.
    $this->getJson('/api/artisans?trade=shoemaker&state=ondo')->assertJsonPath('meta.total', 0);
    $this->getJson('/api/shops/ade-shoes/booking-form')->assertNotFound();
    $this->getJson('/api/shops/ade-shoes')->assertJsonPath('shop.artisan', null)->assertJsonPath('ownerNotice.services', 'pending');

    // Can't send twice while waiting.
    $this->postJson('/api/me/business/services', shoeServices())->assertStatus(409);
});

it('shows the shop among artisans once staff approve, and it can be booked', function () {
    Sanctum::actingAs($this->owner);
    $this->postJson('/api/me/business/services', shoeServices())->assertCreated();

    Sanctum::actingAs($this->staff);
    $this->getJson('/api/admin/businesses?status=services')->assertOk()
        ->assertJsonPath('meta.counts.services', 1)
        ->assertJsonPath('data.0.name', 'Ade Shoes')
        ->assertJsonPath('data.0.artisan.trade.name', 'Shoemaker / cobbler');
    $this->postJson("/api/admin/businesses/{$this->shop->id}/services/approve")->assertOk()
        ->assertJsonPath('data.servicesStatus', 'active');
    Notification::assertSentTo($this->owner, RezlifyEmail::class, fn ($n) => $n->kind === 'business_services_approved');

    $this->getJson('/api/artisans?trade=shoemaker&state=ondo')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.name', 'Ade Shoes');
    $this->getJson('/api/shops/ade-shoes/booking-form')->assertOk();
    // The page shows both: what it sells, and its services.
    $this->getJson('/api/shops/ade-shoes')
        ->assertJsonPath('shop.artisan.trade.slug', 'shoemaker')
        ->assertJsonPath('shop.categories.0.slug', 'fashion-beauty');

    // Already offering services.
    Sanctum::actingAs($this->owner);
    $this->postJson('/api/me/business/services', shoeServices())->assertStatus(409);
});

it('needs a reason to reject services, and the shop can send them again', function () {
    Sanctum::actingAs($this->owner);
    $this->postJson('/api/me/business/services', shoeServices())->assertCreated();

    Sanctum::actingAs($this->staff);
    $this->postJson("/api/admin/businesses/{$this->shop->id}/services/reject")->assertJsonValidationErrors(['reason']);
    $this->postJson("/api/admin/businesses/{$this->shop->id}/services/reject", ['reason' => 'Please add photos of shoes you have repaired.'])->assertOk()
        ->assertJsonPath('data.servicesStatus', 'rejected');
    Notification::assertSentTo($this->owner, RezlifyEmail::class, fn ($n) => $n->kind === 'business_services_rejected');
    expect($this->shop->fresh()->status)->toBe(ShopStatus::Active); // still selling

    Sanctum::actingAs($this->owner);
    $this->postJson('/api/me/business/services', shoeServices())->assertCreated()->assertJsonPath('data.servicesStatus', 'pending');
});

it('checks the services, and only approved businesses can add them', function () {
    Sanctum::actingAs($this->owner);
    $this->postJson('/api/me/business/services', shoeServices(['trade' => 'astronaut']))->assertJsonValidationErrors(['trade']);
    $this->postJson('/api/me/business/services', shoeServices(['service_modes' => ['home']]))->assertJsonValidationErrors(['travel_km']);

    $this->shop->forceFill(['status' => ShopStatus::Suspended])->save();
    $this->postJson('/api/me/business/services', shoeServices())->assertStatus(409);

    Sanctum::actingAs(User::factory()->create()->fresh());
    $this->postJson('/api/me/business/services', shoeServices())->assertStatus(409);
});
