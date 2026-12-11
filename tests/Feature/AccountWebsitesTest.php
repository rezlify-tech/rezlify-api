<?php

use App\Enums\ShopStatus;
use App\Models\City;
use App\Models\Shop;
use App\Models\Site;
use App\Models\State;
use App\Models\User;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function startAccountSite($t, string $name, string $title = 'My website')
{
    return $t->postJson('/api/me/site', ['template_key' => 'blank', 'title' => $title, 'name' => $name]);
}

it('lets someone with no business page make websites, up to five', function () {
    $user = User::factory()->create();
    $user->forceFill(['publishing_free' => true])->save();
    Sanctum::actingAs($user);

    $this->getJson('/api/me/sites')->assertOk()->assertJsonPath('data.sites', [])->assertJsonPath('data.can_create', true);

    startAccountSite($this, 'firstsite')->assertCreated();
    $site = Site::firstWhere('name', 'firstsite');
    expect($site->user_id)->toBe($user->id)->and($site->shop_id)->toBeNull();

    foreach (['second', 'third', 'fourth', 'fifth'] as $name) {
        startAccountSite($this, "{$name}site")->assertCreated();
    }

    $this->getJson('/api/me/sites')->assertOk()->assertJsonCount(5, 'data.sites')->assertJsonPath('data.limit', 5)->assertJsonPath('data.can_create', false);
    startAccountSite($this, 'sixthsite')->assertUnprocessable();
    expect(Site::where('name', 'sixthsite')->exists())->toBeFalse();
});

it('does not let two websites share an address, or take a reserved one', function () {
    Sanctum::actingAs(User::factory()->create());
    startAccountSite($this, 'lagosbakes')->assertCreated();
    startAccountSite($this, 'lagosbakes')->assertUnprocessable()->assertJsonValidationErrors('name');
    startAccountSite($this, 'admin')->assertUnprocessable()->assertJsonValidationErrors('name');

    Sanctum::actingAs(User::factory()->create());
    startAccountSite($this, 'lagosbakes')->assertUnprocessable()->assertJsonValidationErrors('name');
});

it('keeps one person\'s websites away from another person', function () {
    Sanctum::actingAs(User::factory()->create());
    startAccountSite($this, 'private')->assertCreated();
    $id = Site::firstWhere('name', 'private')->id;

    Sanctum::actingAs(User::factory()->create());
    $this->getJson('/api/me/sites')->assertOk()->assertJsonPath('data.sites', []);
    $this->getJson('/api/me/site', ['X-Site' => $id])->assertNotFound();
    $this->deleteJson("/api/me/sites/$id")->assertNotFound();
    expect(Site::whereKey($id)->exists())->toBeTrue();
});

it('links a website to the business page when the person has one, and still finds it through the business', function () {
    $this->seed(StateCitySeeder::class);
    $state = State::first();
    $user = User::factory()->create();
    $shop = new Shop([
        'name' => 'Lens Studio', 'description' => 'Photos.', 'kind' => 'shop', 'state_id' => $state->id,
        'city_id' => City::where('state_id', $state->id)->value('id'), 'address' => '1 Studio Road',
    ]);
    $shop->user_id = $user->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();

    Sanctum::actingAs($user);
    startAccountSite($this, 'lensstudio')->assertCreated();
    $site = Site::firstWhere('name', 'lensstudio');
    expect($site->shop_id)->toBe($shop->id)->and($site->user_id)->toBe($user->id)->and($shop->sites()->count())->toBe(1);

    // A website made the older way, straight through the business, still gets its owner.
    $older = $shop->sites()->create(['template_key' => 'blank', 'title' => 'Older', 'name' => 'oldersite', 'mode' => 'dark']);
    expect($older->fresh()->user_id)->toBe($user->id);
    $this->getJson('/api/me/sites')->assertOk()->assertJsonCount(2, 'data.sites');
});

it('deletes a website without touching the person\'s other websites', function () {
    Sanctum::actingAs(User::factory()->create());
    startAccountSite($this, 'keepthis')->assertCreated();
    startAccountSite($this, 'dropthis')->assertCreated();

    $this->deleteJson('/api/me/sites/'.Site::firstWhere('name', 'dropthis')->id)->assertOk();
    $this->getJson('/api/me/sites')->assertOk()->assertJsonCount(1, 'data.sites')->assertJsonPath('data.sites.0.name', 'keepthis');
});

it('keeps our own addresses for ourselves', function () {
    Sanctum::actingAs(User::factory()->create());

    foreach (['meet', 'studio', 'admin', 'login', 'www', 'billing', 'rezlify'] as $name) {
        startAccountSite($this, $name)->assertUnprocessable()->assertJsonValidationErrors('name');
    }
    expect(Site::count())->toBe(0);
});
