<?php

use App\Models\Category;
use App\Models\City;
use App\Models\Listing;
use App\Models\State;
use App\Models\User;
use App\Models\VehicleItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function vehAd(array $over = []): array
{
    $state = State::query()->firstOrCreate(['slug' => 'ondo'], ['name' => 'Ondo']);
    City::query()->firstOrCreate(['state_id' => $state->id, 'slug' => 'akure'], ['name' => 'Akure']);

    return array_merge([
        'category' => 'vehicle-parts', 'title' => 'Front brake pads', 'description' => 'New original front brake pads in the box.',
        'condition' => 'brand_new', 'price' => '28000', 'quantity' => 4, 'state' => 'ondo', 'city' => 'Akure',
        'specs' => ['group' => 'Brakes', 'part' => 'Brake pads', 'fit' => 'A particular vehicle'],
        'fits' => [['make' => 'Toyota', 'model' => 'Camry', 'from' => 2011, 'to' => 2007]],
        'contact_phone' => '0803 123 4567', 'photos' => [UploadedFile::fake()->image('p.jpg', 600, 600)],
    ], $over);
}

beforeEach(function () {
    Storage::fake(config('rezlify.listings.disk', 'public'));
    config(['rezlify.listings.disk' => config('rezlify.listings.disk', 'public')]);
});

it('has lists staff can read and vehicle categories', function () {
    expect(VehicleItem::query()->where('list', 'car')->where('name', 'Toyota')->firstOrFail()->children()->pluck('name')->all())->toContain('Camry')
        ->and(Category::query()->where('slug', 'vehicles')->firstOrFail()->children()->count())->toBe(7);
    $data = $this->getJson('/api/vehicles/lists')->assertOk()->json('data');
    expect(collect($data['part'])->firstWhere('name', 'Brakes')['children'])->toContain('Brake pads');
});

it('posts a part that fits a car, finds it, and takes no payment', function () {
    config(['rezlify.payments.provider' => 'fake']);
    Sanctum::actingAs($seller = User::factory()->create());
    $this->post('/api/listings', vehAd(['fits' => []]), ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('fits');
    $this->post('/api/listings', vehAd(['contact_phone' => '12']), ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('contact_phone');
    $this->post('/api/listings', vehAd(), ['Accept' => 'application/json'])->assertCreated();
    $ad = Listing::query()->sole();
    $ad->forceFill(['status' => 'active', 'published_at' => now()])->save();
    expect($ad->fits()->first()->only(['make', 'model', 'year_from', 'year_to']))->toBe(['make' => 'Toyota', 'model' => 'Camry', 'year_from' => 2007, 'year_to' => 2011]);

    $found = fn (string $query) => count($this->getJson("/api/listings?category=vehicle-parts&{$query}")->assertOk()->json('data'));
    expect($found('fit_make=toyota&fit_model=Camry&fit_year=2010'))->toBe(1)
        ->and($found('fit_make=Toyota&fit_model=Camry&fit_year=2015'))->toBe(0)
        ->and($found('fit_make=Honda'))->toBe(0);

    Sanctum::actingAs(User::factory()->create());
    $this->getJson("/api/listings/{$ad->id}")->assertOk()->assertJsonPath('data.chatOnly', true)->assertJsonPath('data.canBuyNow', false)->assertJsonPath('data.hasPhone', true)->assertJsonMissing(['+2348031234567']);
    $this->getJson("/api/listings/{$ad->id}/phone")->assertOk()->assertJsonPath('data.phone', '+2348031234567');
    $this->postJson('/api/orders', ['listing_id' => $ad->id, 'delivery_method' => 'meetup'])->assertStatus(422);
});

it('lets staff with settings access change the lists', function () {
    Sanctum::actingAs(User::factory()->create());
    $this->postJson('/api/admin/vehicle-items', ['list' => 'car', 'name' => 'Tesla'])->assertStatus(404);
});
