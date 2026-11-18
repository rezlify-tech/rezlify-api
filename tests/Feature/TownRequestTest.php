<?php

use App\Enums\UserRole;
use App\Models\City;
use App\Models\Listing;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DemoListingSeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([StateCitySeeder::class, CategorySeeder::class]);
    // Reloaded so every column is present, like a real signed-in user (strict mode checks this).
    $this->me = User::factory()->create()->fresh();
    $this->staff = User::factory()->create()->fresh();
    $this->staff->forceFill(['role' => UserRole::Moderator])->save();
});

function ondoTownNames($test): array
{
    $ondo = collect($test->getJson('/api/catalog/locations')->json('data'))->firstWhere('slug', 'ondo');

    return collect($ondo['cities'])->pluck('name')->all();
}

it('lets someone add their town and use it straight away, before staff check it', function () {
    Sanctum::actingAs($this->me);

    $this->postJson('/api/towns', ['state' => 'ondo', 'name' => '  oke   ARO  '])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Oke Aro')
        ->assertJsonPath('data.status', 'pending');

    $town = City::where('slug', 'oke-aro')->first();
    expect($town->added_by)->toBe($this->me->id);

    // Works on their profile now…
    $this->patchJson('/api/me/profile', ['name' => 'Bisi', 'state' => 'ondo', 'city' => 'Oke Aro'])->assertOk();
    expect($this->me->fresh()->city_id)->toBe($town->id);

    // …but doesn't show in the public list until it's approved.
    expect(ondoTownNames($this))->not->toContain('Oke Aro');
});

it('returns the town we already have instead of adding it again', function () {
    Sanctum::actingAs($this->me);

    $this->postJson('/api/towns', ['state' => 'ondo', 'name' => 'akure'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Akure')
        ->assertJsonPath('data.status', 'approved');

    $this->postJson('/api/towns', ['state' => 'ondo', 'name' => 'Oke Aro'])->assertCreated();
    $this->postJson('/api/towns', ['state' => 'ondo', 'name' => 'OKE-ARO'])->assertOk();

    expect(City::where('slug', 'oke-aro')->count())->toBe(1);
});

it('checks the name and limits how many towns one person can have waiting', function () {
    Sanctum::actingAs($this->me);

    $this->postJson('/api/towns', ['state' => 'ondo', 'name' => 'Town 123'])->assertJsonValidationErrors(['name']);
    $this->postJson('/api/towns', ['state' => 'nowhere', 'name' => 'Oke Aro'])->assertJsonValidationErrors(['state']);

    foreach (['Aaa Town', 'Bbb Town', 'Ccc Town', 'Ddd Town', 'Eee Town'] as $name) {
        $this->postJson('/api/towns', ['state' => 'ondo', 'name' => $name])->assertCreated();
    }
    $this->postJson('/api/towns', ['state' => 'ondo', 'name' => 'Fff Town'])->assertUnprocessable();
});

it('needs a signed-in person to add a town', function () {
    $this->postJson('/api/towns', ['state' => 'ondo', 'name' => 'Oke Aro'])->assertUnauthorized();
});

it('shows staff the waiting towns, with how much they are used and lookalikes to merge into', function () {
    Sanctum::actingAs($this->me);
    $this->postJson('/api/towns', ['state' => 'ondo', 'name' => 'Akure Town'])->assertCreated();
    $this->patchJson('/api/me/profile', ['name' => 'Bisi', 'state' => 'ondo', 'city' => 'Akure Town'])->assertOk();

    $this->getJson('/api/admin/towns')->assertNotFound(); // not staff

    Sanctum::actingAs($this->staff);
    $res = $this->getJson('/api/admin/towns?status=pending')->assertOk();

    $res->assertJsonPath('meta.counts.pending', 1)
        ->assertJsonPath('data.0.name', 'Akure Town')
        ->assertJsonPath('data.0.state.slug', 'ondo')
        ->assertJsonPath('data.0.addedBy.id', $this->me->id)
        ->assertJsonPath('data.0.uses.people', 1)
        ->assertJsonPath('data.0.similar.0.slug', 'akure');
});

it('lets staff approve a town, fixing the spelling, so everyone sees it', function () {
    Sanctum::actingAs($this->me);
    $this->postJson('/api/towns', ['state' => 'ondo', 'name' => 'Oke Arro'])->assertCreated();
    $town = City::where('slug', 'oke-arro')->first();

    Sanctum::actingAs($this->staff);
    // Can't be renamed to a town we already have: that's a merge.
    $this->postJson("/api/admin/towns/{$town->id}/approve", ['name' => 'Akure'])->assertUnprocessable();

    $this->postJson("/api/admin/towns/{$town->id}/approve", ['name' => 'oke aro'])->assertOk();

    expect($town->fresh())->status->toBe('approved')->name->toBe('Oke Aro')->slug->toBe('oke-aro');
    expect(ondoTownNames($this))->toContain('Oke Aro');

    $this->postJson("/api/admin/towns/{$town->id}/approve")->assertStatus(409);
});

it('merges a town into the right one, moving ads, profiles and businesses with it', function () {
    $this->seed(DemoListingSeeder::class);
    Sanctum::actingAs($this->me);
    $this->postJson('/api/towns', ['state' => 'ondo', 'name' => 'Akure Town'])->assertCreated();
    $town = City::where('slug', 'akure-town')->first();
    $akure = City::where('state_id', $town->state_id)->where('slug', 'akure')->first();

    $this->patchJson('/api/me/profile', ['name' => 'Bisi', 'state' => 'ondo', 'city' => 'Akure Town'])->assertOk();
    $ad = Listing::first();
    $ad->forceFill(['state_id' => $town->state_id, 'city_id' => $town->id])->save();

    Sanctum::actingAs($this->staff);
    // Only into an approved town in the same state.
    $this->postJson("/api/admin/towns/{$town->id}/merge", ['into' => 'ikeja'])->assertUnprocessable();
    $this->postJson("/api/admin/towns/{$town->id}/merge", ['into' => 'akure'])->assertOk();

    expect(City::find($town->id))->toBeNull();
    expect($this->me->fresh()->city_id)->toBe($akure->id);
    expect($ad->fresh()->city_id)->toBe($akure->id);
});

it('removes a town only when nothing uses it', function () {
    Sanctum::actingAs($this->me);
    $this->postJson('/api/towns', ['state' => 'ondo', 'name' => 'Oke Aro'])->assertCreated();
    $this->postJson('/api/towns', ['state' => 'ondo', 'name' => 'Rubbish Name'])->assertCreated();
    $this->patchJson('/api/me/profile', ['name' => 'Bisi', 'state' => 'ondo', 'city' => 'Oke Aro'])->assertOk();

    Sanctum::actingAs($this->staff);
    $used = City::where('slug', 'oke-aro')->first();
    $unused = City::where('slug', 'rubbish-name')->first();

    $this->deleteJson("/api/admin/towns/{$used->id}")->assertStatus(409);
    $this->deleteJson("/api/admin/towns/{$unused->id}")->assertOk();

    expect(City::find($unused->id))->toBeNull();
    expect(City::find($used->id))->not->toBeNull();
});

it('approves a waiting town once it is on our own list', function () {
    $ondo = \App\Models\State::where('slug', 'ondo')->first();
    // Someone added Igbokoda before it was on the list.
    City::where('state_id', $ondo->id)->where('slug', 'igbokoda')->update(['status' => 'pending', 'added_by' => $this->me->id]);

    $this->seed(StateCitySeeder::class);

    expect(City::where('state_id', $ondo->id)->where('slug', 'igbokoda')->value('status'))->toBe('approved');
});
