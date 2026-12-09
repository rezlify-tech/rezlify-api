<?php

use App\Enums\ShopStatus;
use App\Models\City;
use App\Models\Shop;
use App\Models\SiteGallery;
use App\Models\State;
use App\Models\User;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function galleryOwner(string $name = 'Lens Studio', string $slug = 'lensstudio'): array
{
    $state = State::first();
    $shop = new Shop([
        'name' => $name, 'description' => 'Photos.', 'kind' => 'shop', 'state_id' => $state->id,
        'city_id' => City::where('state_id', $state->id)->value('id'), 'address' => '1 Studio Road',
    ]);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    $site = $shop->site()->create(['template_key' => 'lens', 'mode' => 'light', 'title' => $name, 'name' => $slug]);

    return [$shop->user->fresh(), $site];
}

beforeEach(function () {
    $this->seed(StateCitySeeder::class);
    Storage::fake('public');
    Storage::fake('local');
    [$this->owner, $this->site] = galleryOwner();
    Sanctum::actingAs($this->owner);
});

function newProject($t, array $over = []): array
{
    return $t->postJson('/api/me/site/galleries', $over + ['title' => 'Ada 30th birthday'])->assertCreated()->json('data');
}

function addPhoto($t, int $id, string $name = 'a.jpg')
{
    return $t->postJson("/api/me/site/galleries/$id/photos", ['photo' => UploadedFile::fake()->image($name, 1200, 800)]);
}

it('makes a project with a private link, 20 free pictures and web downloads', function () {
    $g = newProject($this);

    expect($g['title'])->toBe('Ada 30th birthday')
        ->and($g['token'])->toHaveLength(24)
        ->and($g['photo_limit'])->toBe(20)
        ->and($g['download'])->toBe('web')
        ->and($g['share_url'])->toContain('/gallery/'.$g['token'])
        ->and($g['photos'])->toBe([]);

    $this->getJson('/api/me/site/galleries')->assertOk()->assertJsonCount(1, 'data');
    $this->postJson('/api/me/site/galleries', [])->assertUnprocessable();
    $this->postJson('/api/me/site/galleries', ['title' => 'x', 'download' => 'everything'])->assertUnprocessable();
});

it('uploads pictures and stops at the limit of the project', function () {
    $g = newProject($this);
    SiteGallery::whereKey($g['id'])->update(['photo_limit' => 2]);

    addPhoto($this, $g['id'])->assertCreated()->assertJsonPath('data.photo_count', 1);
    addPhoto($this, $g['id'], 'b.jpg')->assertCreated()->assertJsonPath('data.photo_count', 2);
    addPhoto($this, $g['id'], 'c.jpg')->assertUnprocessable()->assertJsonValidationErrors('photo');

    $this->getJson("/api/me/site/galleries/{$g['id']}")->assertJsonPath('data.photo_count', 2);

    // A bigger limit lets the next one in.
    SiteGallery::whereKey($g['id'])->update(['photo_limit' => 3]);
    addPhoto($this, $g['id'], 'c.jpg')->assertCreated();
    $this->postJson("/api/me/site/galleries/{$g['id']}/photos", ['photo' => UploadedFile::fake()->create('n.pdf', 10, 'application/pdf')])->assertUnprocessable();
});

it('lets anyone with the link see the pictures, without revealing where originals are kept', function () {
    $g = newProject($this);
    addPhoto($this, $g['id']);

    Sanctum::actingAs(User::factory()->create());
    $seen = $this->getJson('/api/galleries/'.$g['token'])->assertOk()->json('data');

    expect($seen['title'])->toBe('Ada 30th birthday')
        ->and($seen['photos'])->toHaveCount(1)
        ->and($seen['photos'][0])->toHaveKeys(['id', 'url', 'width', 'height'])
        ->and($seen['photos'][0])->not->toHaveKey('original_path')
        ->and($seen['site']['title'])->toBe('Lens Studio')
        ->and($seen)->not->toHaveKey('share_url');

    $this->getJson('/api/galleries/'.str_repeat('a', 24))->assertNotFound();
});

it('downloads by the setting the photographer chose', function () {
    $g = newProject($this, ['download' => 'off']);
    $photo = addPhoto($this, $g['id'], 'party.jpg')->json('data.id');
    $url = "/api/galleries/{$g['token']}/photos/$photo/download";

    $this->get($url)->assertForbidden();

    $this->patchJson("/api/me/site/galleries/{$g['id']}", ['download' => 'web'])->assertOk()->assertJsonPath('data.download', 'web');
    $this->get($url)->assertOk()->assertDownload();

    $this->patchJson("/api/me/site/galleries/{$g['id']}", ['download' => 'original'])->assertOk();
    $this->get($url)->assertOk()->assertDownload('party.jpg');
});

it('closes a project when it is switched off, and removes its files when deleted', function () {
    $g = newProject($this);
    addPhoto($this, $g['id']);
    expect(Storage::disk('public')->allFiles())->not->toBeEmpty();

    $this->patchJson("/api/me/site/galleries/{$g['id']}", ['is_active' => false])->assertOk();
    $this->getJson('/api/galleries/'.$g['token'])->assertNotFound();

    $this->deleteJson("/api/me/site/galleries/{$g['id']}")->assertOk();
    expect(SiteGallery::count())->toBe(0)->and(Storage::disk('public')->allFiles())->toBe([])->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('keeps one photographer out of another one\'s projects', function () {
    $g = newProject($this);
    [$other] = galleryOwner('Other Studio', 'otherstudio');
    Sanctum::actingAs($other);

    $this->getJson("/api/me/site/galleries/{$g['id']}")->assertNotFound();
    addPhoto($this, $g['id'])->assertNotFound();
    $this->deleteJson("/api/me/site/galleries/{$g['id']}")->assertNotFound();
    $this->getJson('/api/me/site/galleries')->assertJsonCount(0, 'data');
});

it('removes one picture', function () {
    $g = newProject($this);
    $a = addPhoto($this, $g['id'])->json('data.id');
    addPhoto($this, $g['id'], 'b.jpg');

    $this->deleteJson("/api/me/site/galleries/{$g['id']}/photos/$a")->assertOk()->assertJsonPath('data.photo_count', 1);
});
