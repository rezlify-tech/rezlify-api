<?php

use App\Models\Site;
use App\Models\SiteGallery;
use App\Models\SiteGalleryPhoto;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function albumSite(User $user, string $name, bool $published = true): Site
{
    $site = new Site(['template_key' => 'hearth', 'mode' => 'dark', 'title' => 'Hearth Church', 'name' => $name]);
    $site->user_id = $user->id;
    $site->save();
    if ($published) {
        $site->forceFill(['published' => ['title' => 'Hearth Church', 'pages' => []]])->save();
    }

    return $site;
}

function album(User $user, string $title, ?Site $site, array $with = [], int $photos = 2): SiteGallery
{
    $gallery = new SiteGallery(['title' => $title] + $with);
    $gallery->user_id = $user->id;
    $gallery->save();
    foreach (range(1, $photos) as $n) {
        SiteGalleryPhoto::create(['site_gallery_id' => $gallery->id, 'path' => "galleries/{$gallery->id}-{$n}.jpg", 'width' => 800, 'height' => 600, 'position' => $n]);
    }
    if ($site) {
        $gallery->forceFill(['showcase_site_id' => $site->id])->save();
    }

    return $gallery;
}

it('lets an owner show a project on their own website, and turn it off again', function () {
    $user = User::factory()->create();
    $site = albumSite($user, 'hearthalbums');
    Sanctum::actingAs($user);

    $id = $this->postJson('/api/me/site/galleries', ['title' => 'Christmas carols', 'showcase_site_id' => $site->id])
        ->assertCreated()->assertJsonPath('data.showcase_site_id', $site->id)->json('data.id');

    $this->patchJson("/api/me/site/galleries/{$id}", ['showcase_site_id' => null])->assertOk()->assertJsonPath('data.showcase_site_id', null);
});

it('does not show a project anywhere until the owner switches it on', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $this->postJson('/api/me/site/galleries', ['title' => 'Private shoot'])->assertCreated()->assertJsonPath('data.showcase_site_id', null);
});

it('refuses to show a project on somebody else\'s website', function () {
    $owner = User::factory()->create();
    $other = albumSite(User::factory()->create(), 'someoneelse');
    Sanctum::actingAs($owner);

    $this->postJson('/api/me/site/galleries', ['title' => 'Sneaky', 'showcase_site_id' => $other->id])->assertUnprocessable()->assertJsonValidationErrors('showcase_site_id');
});

it('lists on the website only the projects switched on for it, and never what is switched off or has run out', function () {
    $user = User::factory()->create();
    $site = albumSite($user, 'albumsite');
    $elsewhere = albumSite($user, 'albumother');

    album($user, 'Sunday service', $site);
    album($user, 'Not switched on', null);
    album($user, 'On the other website', $elsewhere);
    album($user, 'Switched off', $site, ['is_active' => false]);
    $old = album($user, 'Ran out', $site);
    $old->forceFill(['expires_at' => now()->subDay()])->save();

    $titles = collect($this->getJson('/api/sites/albumsite/albums')->assertOk()->json('data'))->pluck('title')->all();

    expect($titles)->toBe(['Sunday service']);
});

it('shows the pictures of an open project and keeps a PIN project\'s pictures to itself', function () {
    $user = User::factory()->create();
    $site = albumSite($user, 'albumpins');

    album($user, 'Open day', $site);
    album($user, 'Family only', $site, ['pin' => '1234']);

    $albums = collect($this->getJson('/api/sites/albumpins/albums')->assertOk()->json('data'))->keyBy('title');

    expect($albums['Open day']['locked'])->toBeFalse()
        ->and($albums['Open day']['photos'])->toHaveCount(2)
        ->and($albums['Open day']['count'])->toBe(2)
        ->and($albums['Open day']['url'])->toContain('/gallery/'.$albums['Open day']['token'])
        ->and($albums['Family only']['locked'])->toBeTrue()
        ->and($albums['Family only']['photos'])->toBe([])
        ->and($albums['Family only']['cover'])->toBeNull();
});

it('has no albums for a website that does not exist or is switched off', function () {
    $user = User::factory()->create();
    $site = albumSite($user, 'albumpaused');
    $site->forceFill(['suspended_at' => now()])->save();
    album($user, 'Hidden', $site);

    $this->getJson('/api/sites/albumpaused/albums')->assertNotFound();
    $this->getJson('/api/sites/nosuchsite/albums')->assertNotFound();
});

it('knows the photo albums section', function () {
    expect(\App\Support\SiteSectionTypes::TYPES)->toContain('albums');
});
