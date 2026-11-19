<?php

use App\Enums\UserRole;
use App\Models\Shop;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([StateCitySeeder::class, CategorySeeder::class]);
    config(['rezlify.listings.disk' => 'public']);
    Storage::fake('public');
    Storage::fake('local');
    Notification::fake();

    // Reloaded so every column is present, like a real signed-in user (strict mode checks this).
    $this->artisan = User::factory()->create()->fresh();
    Sanctum::actingAs($this->artisan);
});

/** A complete artisan application; override any field. */
function artisanApplication(array $overrides = []): array
{
    return array_merge([
        'kind' => 'artisan',
        'name' => 'Babs Cuts',
        'description' => 'Clean fades, beards and kids cuts. Home service available across Akure.',
        'trade' => 'barber',
        'extra_trades' => ['hairstylist'],
        'service_modes' => ['walk_in', 'home'],
        'travel_km' => 15,
        'years_experience' => 6,
        'state' => 'ondo',
        'city' => 'Akure',
        'address' => '5 Oyemekun Road, Akure',
        'photos' => [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.jpg'), UploadedFile::fake()->image('c.jpg')],
        'cover' => 0,
        'storefront' => 1,
    ], $overrides);
}

it('lets an artisan apply with their trade, how they work and how far they travel', function () {
    $this->post('/api/me/business', artisanApplication(), ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.kind', 'artisan')
        ->assertJsonPath('data.artisan.trade.slug', 'barber')
        ->assertJsonPath('data.artisan.trade.groupName', 'Beauty and grooming')
        ->assertJsonPath('data.artisan.extraTrades.0.name', 'Hairstylist and braider')
        ->assertJsonPath('data.artisan.modes', ['home', 'walk_in'])
        ->assertJsonPath('data.artisan.travelKm', 15)
        ->assertJsonPath('data.artisan.yearsExperience', 6)
        ->assertJsonPath('data.categories', [])
        ->assertJsonPath('data.servicesStatus', 'pending');

    $shop = Shop::first();
    expect($shop->kind)->toBe('artisan')->and($shop->trade)->toBe('barber');
});

it('does not ask artisans what they sell, or for a CAC certificate', function () {
    $this->post('/api/me/business', artisanApplication(), ['Accept' => 'application/json'])->assertCreated();

    expect(Shop::first()->cac_number)->toBeNull();
});

// Applying is limited to 5 tries per 10 minutes, so the checks are split in two.
it('checks the trade and how the artisan works', function () {
    $headers = ['Accept' => 'application/json'];

    $this->post('/api/me/business', artisanApplication(['trade' => null]), $headers)->assertJsonValidationErrors(['trade']);
    $this->post('/api/me/business', artisanApplication(['trade' => 'astronaut']), $headers)->assertJsonValidationErrors(['trade']);
    $this->post('/api/me/business', artisanApplication(['service_modes' => []]), $headers)->assertJsonValidationErrors(['service_modes']);
    $this->post('/api/me/business', artisanApplication(['service_modes' => ['teleport']]), $headers)->assertJsonValidationErrors(['service_modes.0']);

    expect(Shop::count())->toBe(0);
});

it('checks the extra trades and travel distance', function () {
    $headers = ['Accept' => 'application/json'];

    $this->post('/api/me/business', artisanApplication(['extra_trades' => ['tailor', 'cleaner', 'painter', 'graphic-designer', 'web-developer']]), $headers)->assertJsonValidationErrors(['extra_trades']);
    // The main trade again as an extra one.
    $this->post('/api/me/business', artisanApplication(['extra_trades' => ['barber']]), $headers)->assertJsonValidationErrors(['extra_trades']);
    // Comes to customers but didn't say how far.
    $this->post('/api/me/business', artisanApplication(['travel_km' => null]), $headers)->assertJsonValidationErrors(['travel_km']);

    expect(Shop::count())->toBe(0);
});

it('does not need a travel distance for artisans customers come to', function () {
    $this->post('/api/me/business', artisanApplication(['service_modes' => ['walk_in'], 'travel_km' => null]), ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.artisan.travelKm', null);
});

it('still asks shops what they sell, and keeps them as shops', function () {
    $shop = artisanApplication(['kind' => 'shop', 'name' => 'Mama Tee Fabrics']);
    unset($shop['trade'], $shop['extra_trades'], $shop['service_modes'], $shop['travel_km'], $shop['years_experience']);

    $this->post('/api/me/business', $shop, ['Accept' => 'application/json'])->assertJsonValidationErrors(['categories']);

    $this->post('/api/me/business', [...$shop, 'categories' => ['fashion-beauty']], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.kind', 'shop')
        ->assertJsonPath('data.artisan', null);
});

it('shows staff the trade when reviewing', function () {
    $this->post('/api/me/business', artisanApplication(), ['Accept' => 'application/json'])->assertCreated();

    $staff = User::factory()->create()->fresh();
    $staff->forceFill(['role' => UserRole::Moderator])->save();
    Sanctum::actingAs($staff);

    $this->getJson('/api/admin/businesses?status=pending')->assertOk()
        ->assertJsonPath('data.0.kind', 'artisan')
        ->assertJsonPath('data.0.artisan.trade.name', 'Barber');
});

it('lists the trades for the website and apps', function () {
    $groups = collect($this->getJson('/api/catalog/trades')->assertOk()->json('data'));

    expect($groups->pluck('slug'))->toContain('beauty', 'fashion', 'events-food');
    $beauty = $groups->firstWhere('slug', 'beauty');
    expect(collect($beauty['trades'])->firstWhere('slug', 'barber')['modes'])->toBe(['walk_in', 'home']);
});

it('turns the services on when staff approve an artisan application', function () {
    $this->post('/api/me/business', artisanApplication(), ['Accept' => 'application/json'])->assertCreated();
    $shop = Shop::first();

    $staff = User::factory()->create()->fresh();
    $staff->forceFill(['role' => UserRole::Moderator])->save();
    Sanctum::actingAs($staff);
    $this->postJson("/api/admin/businesses/{$shop->id}/approve")->assertOk()
        ->assertJsonPath('data.servicesStatus', 'active');

    expect($shop->fresh()->offersServices())->toBeTrue();
    $this->getJson('/api/artisans?trade=barber&state=ondo')->assertJsonPath('meta.total', 1);
});

it('takes professionals too, with services from both sides', function () {
    $this->post('/api/me/business', artisanApplication([
        'kind' => 'professional',
        'name' => 'Swift Registrations',
        'description' => 'CAC, SCUML and trademark registration for small businesses, done fast and right.',
        'trade' => 'cac-agent',
        'extra_trades' => ['scuml-agent', 'trademark-agent', 'business-plan-writer', 'tailor'],
        'service_modes' => ['online', 'walk_in'],
        'travel_km' => null,
    ]), ['Accept' => 'application/json'])->assertCreated();

    $shop = Shop::first();
    expect($shop->kind)->toBe('professional')
        ->and($shop->trade)->toBe('cac-agent')
        ->and($shop->extra_trades)->toBe(['scuml-agent', 'trademark-agent', 'business-plan-writer', 'tailor'])
        ->and($shop->service_modes)->toBe(['walk_in', 'online'])
        ->and($shop->services_status)->toBe(Shop::SERVICES_PENDING);
});
