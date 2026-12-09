<?php

use App\Enums\ShopStatus;
use App\Models\City;
use App\Models\Shop;
use App\Models\SiteGallery;
use App\Models\SiteGalleryPhoto;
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

/* ------------------------------ PIN and expiry ------------------------------ */

function unlockKey($t, string $token, string $pin): string
{
    return $t->postJson("/api/galleries/$token/unlock", ['pin' => $pin])->assertOk()->json('data.access');
}

it('asks for a PIN before showing or downloading, and lets the right PIN in', function () {
    $g = newProject($this, ['pin' => '4821']);
    $photo = addPhoto($this, $g['id'], 'party.jpg')->json('data.id');
    $view = '/api/galleries/'.$g['token'];
    $download = "$view/photos/$photo/download";

    // The photographer can read the PIN back to tell the client.
    expect($g['pin'])->toBe('4821');

    // Without it: only the photographer's name, nothing from inside the project.
    $this->getJson($view)->assertUnauthorized()->assertJsonPath('pin_required', true)->assertJsonPath('site.title', 'Lens Studio')->assertJsonMissingPath('data');
    $this->get($download)->assertUnauthorized();

    $this->postJson("$view/unlock", ['pin' => '0000'])->assertUnprocessable()->assertJsonValidationErrors('pin');
    $access = unlockKey($this, $g['token'], '4821');
    expect($access)->not->toBeEmpty();

    $this->getJson($view, ['X-Gallery-Access' => $access])->assertOk()->assertJsonCount(1, 'data.photos');
    $this->get($download, ['X-Gallery-Access' => $access])->assertOk()->assertDownload();
    $this->getJson($view, ['X-Gallery-Access' => 'not-the-key'])->assertUnauthorized();
});

it('signs everyone out when the PIN changes, and opens the project when the PIN is removed', function () {
    $g = newProject($this, ['pin' => '4821']);
    $view = '/api/galleries/'.$g['token'];
    $old = unlockKey($this, $g['token'], '4821');

    $this->patchJson("/api/me/site/galleries/{$g['id']}", ['pin' => '123456'])->assertOk()->assertJsonPath('data.pin', '123456');
    $this->getJson($view, ['X-Gallery-Access' => $old])->assertUnauthorized();
    $this->postJson("$view/unlock", ['pin' => '4821'])->assertUnprocessable();
    $this->getJson($view, ['X-Gallery-Access' => unlockKey($this, $g['token'], '123456')])->assertOk();

    $this->patchJson("/api/me/site/galleries/{$g['id']}", ['pin' => null])->assertOk()->assertJsonPath('data.pin', null);
    $this->getJson($view)->assertOk();
});

it('only takes a PIN of 4 to 6 digits and an expiry that is not in the past', function () {
    $this->postJson('/api/me/site/galleries', ['title' => 'x', 'pin' => '123'])->assertUnprocessable()->assertJsonValidationErrors('pin');
    $this->postJson('/api/me/site/galleries', ['title' => 'x', 'pin' => '1234567'])->assertUnprocessable()->assertJsonValidationErrors('pin');
    $this->postJson('/api/me/site/galleries', ['title' => 'x', 'pin' => 'abcd'])->assertUnprocessable()->assertJsonValidationErrors('pin');
    $this->postJson('/api/me/site/galleries', ['title' => 'x', 'expires_at' => '2020-01-01'])->assertUnprocessable()->assertJsonValidationErrors('expires_at');
});

it('stops working after its expiry day, but the photographer can still see it and open it again', function () {
    $g = newProject($this, ['expires_at' => now()->addDays(3)->toDateString()]);
    $photo = addPhoto($this, $g['id'])->json('data.id');
    $view = '/api/galleries/'.$g['token'];

    expect($g['expires_at'])->toBe(now()->addDays(3)->toDateString())->and($g['is_expired'])->toBeFalse();
    $this->getJson($view)->assertOk();

    $this->travel(4)->days();

    $this->getJson($view)->assertStatus(410);
    $this->get("$view/photos/$photo/download")->assertStatus(410);
    $this->postJson("$view/unlock", ['pin' => '1234'])->assertStatus(410);
    $this->getJson("/api/me/site/galleries/{$g['id']}")->assertOk()->assertJsonPath('data.is_expired', true);

    $this->patchJson("/api/me/site/galleries/{$g['id']}", ['expires_at' => now()->addDays(10)->toDateString()])->assertOk()->assertJsonPath('data.is_expired', false);
    $this->getJson($view)->assertOk();

    $this->patchJson("/api/me/site/galleries/{$g['id']}", ['expires_at' => null])->assertOk()->assertJsonPath('data.expires_at', null);
});

/* -------------------------------- download all -------------------------------- */

function readZip($response): ZipArchive
{
    $file = tempnam(sys_get_temp_dir(), 'gal');
    file_put_contents($file, $response->streamedContent());
    $zip = new ZipArchive();
    expect($zip->open($file))->toBeTrue();

    return $zip;
}

it('bundles every picture into one zip, in the size the photographer allows', function () {
    if (! class_exists(ZipArchive::class)) {
        $this->markTestSkipped('The zip extension is not installed.');
    }

    $g = newProject($this, ['download' => 'web']);
    addPhoto($this, $g['id'], 'party.jpg');
    addPhoto($this, $g['id'], 'party.jpg');
    $photos = SiteGalleryPhoto::orderBy('id')->get();
    $url = "/api/galleries/{$g['token']}/download-all";

    $response = $this->get($url)->assertOk();
    expect($response->headers->get('Content-Type'))->toContain('application/zip')
        ->and($response->headers->get('Content-Disposition'))->toContain('ada-30th-birthday.zip');

    // The web size of each picture, named after the original, the second one told apart.
    $zip = readZip($response);
    expect($zip->numFiles)->toBe(2)
        ->and($zip->getNameIndex(0))->toStartWith('party.')
        ->and($zip->getNameIndex(1))->toStartWith('party (2).')
        ->and($zip->getFromIndex(0))->toBe(Storage::disk('public')->get($photos[0]->path))
        ->and($zip->getFromIndex(1))->toBe(Storage::disk('public')->get($photos[1]->path));

    // Original: the file as it was uploaded.
    $this->patchJson("/api/me/site/galleries/{$g['id']}", ['download' => 'original'])->assertOk();
    $zip = readZip($this->get($url)->assertOk());
    expect($zip->numFiles)->toBe(2)
        ->and($zip->getFromIndex(0))->toBe(Storage::disk('public')->get($photos[0]->original_path))
        ->and($zip->getFromIndex(1))->toBe(Storage::disk('public')->get($photos[1]->original_path));
});

it('only bundles what the visitor may see', function () {
    $g = newProject($this, ['download' => 'off']);
    addPhoto($this, $g['id']);
    $url = "/api/galleries/{$g['token']}/download-all";

    $this->get($url)->assertForbidden();

    $this->patchJson("/api/me/site/galleries/{$g['id']}", ['download' => 'web', 'pin' => '4821'])->assertOk();
    $this->get($url)->assertUnauthorized();
    $key = unlockKey($this, $g['token'], '4821');
    $this->get($url, ['X-Gallery-Access' => $key])->assertOk();

    SiteGallery::whereKey($g['id'])->update(['expires_at' => now()->subDay()]);
    $this->get($url, ['X-Gallery-Access' => $key])->assertStatus(410);
});

it('has nothing to bundle in an empty project', function () {
    $g = newProject($this);

    $this->get("/api/galleries/{$g['token']}/download-all")->assertNotFound();
});

it('lets a client heart pictures, and shows the photographer the picks and their file names', function () {
    $g = newProject($this);
    $first = addPhoto($this, $g['id'], 'IMG_0101.jpg')->json('data.id');
    $second = addPhoto($this, $g['id'], 'IMG_0102.jpg')->json('data.id');
    $link = "/api/galleries/{$g['token']}";

    expect($this->getJson($link)->json('data.photos.0.favourite'))->toBeFalse();

    Sanctum::actingAs(User::factory()->create());
    $this->putJson("$link/photos/$second/favourite", ['favourite' => true])->assertOk()->assertJsonPath('data.favourite', true)->assertJsonPath('data.favourite_count', 1);
    // Saying it again changes nothing.
    $this->putJson("$link/photos/$second/favourite", ['favourite' => true])->assertOk()->assertJsonPath('data.favourite_count', 1);

    $client = $this->getJson($link)->json('data');
    expect($client['photos'][0]['favourite'])->toBeFalse()->and($client['photos'][1]['favourite'])->toBeTrue()
        ->and($client['photos'][1])->not->toHaveKey('name');

    Sanctum::actingAs($this->owner);
    $mine = $this->getJson("/api/me/site/galleries/{$g['id']}")->assertOk()->json('data');
    expect($mine['favourite_count'])->toBe(1)->and($mine['photos'][1]['favourite'])->toBeTrue()->and($mine['photos'][1]['name'])->toBe('IMG_0102.jpg');

    $this->putJson("$link/photos/$second/favourite", ['favourite' => false])->assertOk()->assertJsonPath('data.favourite_count', 0);
    $this->putJson("$link/photos/$first/favourite", [])->assertUnprocessable();
    $this->putJson("$link/photos/999999/favourite", ['favourite' => true])->assertNotFound();
});

it('keeps hearts behind the PIN, off when switched off, and out of other projects', function () {
    $g = newProject($this, ['pin' => '4821']);
    $photo = addPhoto($this, $g['id'])->json('data.id');
    $url = "/api/galleries/{$g['token']}/photos/$photo/favourite";

    $this->putJson($url, ['favourite' => true])->assertUnauthorized();
    $key = unlockKey($this, $g['token'], '4821');
    $this->putJson($url, ['favourite' => true], ['X-Gallery-Access' => $key])->assertOk();

    $this->patchJson("/api/me/site/galleries/{$g['id']}", ['allow_favourites' => false])->assertOk()->assertJsonPath('data.allow_favourites', false);
    $this->putJson($url, ['favourite' => false], ['X-Gallery-Access' => $key])->assertForbidden();

    // A picture from another project cannot be hearted through this link.
    $other = newProject($this, ['title' => 'Other']);
    $theirs = addPhoto($this, $other['id'])->json('data.id');
    $this->patchJson("/api/me/site/galleries/{$g['id']}", ['allow_favourites' => true])->assertOk();
    $this->putJson("/api/galleries/{$g['token']}/photos/$theirs/favourite", ['favourite' => true], ['X-Gallery-Access' => $key])->assertNotFound();
});

it('works for someone with no website at all, with a link on Rezlify itself', function () {
    $person = User::factory()->create(['name' => 'Tobi Lens']);
    Sanctum::actingAs($person);

    $g = newProject($this);
    expect($g['share_url'])->toBe(config('rezlify.web_url').'/gallery/'.$g['token']);

    addPhoto($this, $g['id'])->assertCreated();
    $seen = $this->getJson('/api/galleries/'.$g['token'])->assertOk()->json('data');
    expect($seen['photos'])->toHaveCount(1)->and($seen['site']['title'])->toBe('Tobi Lens')->and($seen['site']['name'])->toBeNull();

    // Their list is theirs: the first photographer's projects are not in it.
    $this->getJson('/api/me/site/galleries')->assertOk()->assertJsonCount(1, 'data');
});

it('keeps a project made through a website on that website\'s address, and keeps it when the website goes', function () {
    $old = new SiteGallery(['title' => 'Older project']);
    $old->user_id = $this->owner->id;
    $old->site_id = $this->site->id;
    $old->save();

    $list = $this->getJson('/api/me/site/galleries')->assertOk()->json('data');
    expect($list[0]['share_url'])->toContain('lensstudio')->and($list[0]['share_url'])->toContain($old->token);

    $this->site->delete();
    expect(SiteGallery::whereKey($old->id)->exists())->toBeTrue();
    $after = $this->getJson('/api/me/site/galleries')->assertOk()->json('data');
    expect($after[0]['share_url'])->toBe(config('rezlify.web_url').'/gallery/'.$old->token);
});
