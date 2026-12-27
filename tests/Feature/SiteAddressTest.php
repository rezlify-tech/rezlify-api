<?php

use App\Models\Site;
use App\Models\SiteOldName;
use App\Models\User;
use App\Support\SiteAddress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function sadStart(string $title, ?string $name = null): Site
{
    Sanctum::actingAs($user = User::factory()->create());
    $body = ['template_key' => \App\Support\SiteTemplates::startable()[0], 'title' => $title] + ($name ? ['name' => $name] : []);
    test()->postJson('/api/me/site', $body)->assertCreated();

    return Site::query()->where('user_id', $user->id)->latest('id')->firstOrFail();
}

function sadRename(Site $site, ?string $name): \Illuminate\Testing\TestResponse
{
    Sanctum::actingAs($site->user()->first());

    return test()->patchJson('/api/me/site', ['name' => $name], ['X-Site' => (string) $site->id]);
}

it('makes an address from the first name of the business', function (string $title, ?string $expected) {
    expect(SiteAddress::suggest($title))->toBe($expected);
})->with([
    ['Grace Bakery', 'grace'],
    ['The Grace Bakery', 'grace'],
    ["Grace's Kitchen", 'grace'],
    ['Olúmidé Ventures', 'olumide'],
    ['Jo Foods', 'jofoods'],
    ['247 Logistics', '247logistics'],
    ['Mr. Biggs Grill', 'biggs'],
    ['Events by Tola', 'events2'],
    ['My website', null],
    ['&&', null],
    ['Rezlify Fans', null],
]);

it('numbers an address that is already taken', function () {
    expect(sadStart('Grace Bakery')->name)->toBe('grace')
        ->and(sadStart('Grace Hotel')->name)->toBe('grace2')
        ->and(sadStart('Grace Stores')->name)->toBe('grace3');
});

it('keeps the address the owner typed', function () {
    expect(sadStart('Grace Bakery', 'akurecakes')->name)->toBe('akurecakes');
});

it('says which address is free when the wanted one is taken', function () {
    sadStart('Grace Bakery');
    $mine = sadStart('Ada Stores');

    sadRename($mine, 'grace')->assertStatus(422)->assertJsonValidationErrors(['name' => 'grace2.rezlify.com is free']);
    sadRename($mine, 'studio')->assertStatus(422)->assertJsonValidationErrors('name');
    // Saving other details with its own address is fine.
    sadRename($mine, 'ada')->assertOk();
});

it('forwards the old address of a live website, and keeps it for its owner', function () {
    $site = sadStart('Grace Bakery');
    $site->publish();

    sadRename($site, 'gracecakes')->assertOk()->assertJsonPath('data.old_names', ['grace']);

    $this->getJson('/api/sites/grace')->assertStatus(404)->assertJsonPath('moved', 'gracecakes');
    $this->getJson('/api/sites/gracecakes')->assertOk();
    // Nobody else can take the old one, by choosing it or automatically.
    $other = sadStart('Grace Hotel');
    expect($other->name)->toBe('grace2');
    sadRename($other, 'grace')->assertStatus(422);

    // The owner can go back to it, and then the other one forwards instead.
    sadRename($site, 'grace')->assertOk();
    $this->getJson('/api/sites/grace')->assertOk();
    $this->getJson('/api/sites/gracecakes')->assertStatus(404)->assertJsonPath('moved', 'grace');
});

it('frees the old address at once when the website was never live', function () {
    $site = sadStart('Grace Bakery');
    sadRename($site, 'gracecakes')->assertOk();

    expect(SiteOldName::query()->count())->toBe(0)->and(sadStart('Grace Hotel')->name)->toBe('grace');
});

it('does not let a live website lose its address', function () {
    $site = sadStart('Grace Bakery');
    $site->publish();

    sadRename($site, null)->assertStatus(422)->assertJsonValidationErrors('name');
    expect($site->fresh()->name)->toBe('grace');
});

it('keeps only the last few old addresses', function () {
    $site = sadStart('Grace Bakery');
    $site->publish();
    foreach (range(1, SiteAddress::KEPT + 2) as $n) {
        sadRename($site, "cakes-{$n}")->assertOk();
        $this->travel(1)->minutes();
    }

    expect(SiteOldName::query()->count())->toBe(SiteAddress::KEPT)
        ->and(SiteOldName::query()->where('name', 'grace')->exists())->toBeFalse();
});
