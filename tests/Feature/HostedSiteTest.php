<?php

use App\Models\HostedSite;
use App\Models\User;
use App\Services\Moderation\UserModeration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->hostingFolder = sys_get_temp_dir().'/rz-hosted-'.uniqid();
    config(['hosting.path' => $this->hostingFolder, 'hosting.min_free_bytes' => 0]);
    $this->owner = User::factory()->create(['email_verified_at' => now()]);
    Sanctum::actingAs($this->owner);
});

afterEach(fn () => File::deleteDirectory($this->hostingFolder));

/** @param array<string, string> $files */
function hostedZip(array $files): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'rzzip');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    foreach ($files as $name => $body) {
        $zip->addFromString($name, $body);
    }
    $zip->close();

    return new UploadedFile($path, 'site.zip', 'application/zip', null, true);
}

function hostedPage(string $heading): string
{
    return "<!DOCTYPE html><html><body><h1>{$heading}</h1></body></html>";
}

it('publishes pasted code, updates it, restores a version and takes it down', function () {
    $id = $this->postJson('/api/me/hosted-sites', ['name' => 'MamaPut', 'code' => hostedPage('One')])
        ->assertCreated()
        ->assertJsonPath('data.url', 'https://mamaput.sites.rezlify.com')
        ->assertJsonPath('data.live_version', 1)
        ->json('data.id');
    $live = $this->hostingFolder.'/mamaput/live/index.html';
    expect(File::get($live))->toContain('One');

    $this->postJson("/api/me/hosted-sites/{$id}/versions", ['code' => hostedPage('Two')])->assertOk()->assertJsonPath('data.live_version', 2);
    expect(File::get($live))->toContain('Two');

    $this->postJson("/api/me/hosted-sites/{$id}/versions/1/restore")->assertOk()->assertJsonPath('data.live_version', 1);
    expect(File::get($live))->toContain('One');

    $this->postJson("/api/me/hosted-sites/{$id}/take-down")->assertOk()->assertJsonPath('data.status', 'taken_down');
    expect(file_exists($live))->toBeFalse();
});

it('keeps only the latest versions', function () {
    $id = $this->postJson('/api/me/hosted-sites', ['name' => 'many', 'code' => hostedPage('1')])->json('data.id');
    foreach (range(2, 7) as $n) {
        $this->postJson("/api/me/hosted-sites/{$id}/versions", ['code' => hostedPage((string) $n)])->assertOk();
    }
    $this->getJson("/api/me/hosted-sites/{$id}")->assertJsonCount(5, 'data.versions');
    expect(is_dir($this->hostingFolder.'/many/v1'))->toBeFalse()->and(is_dir($this->hostingFolder.'/many/v7'))->toBeTrue();
});

it('publishes the built folder of a zipped project and leaves hidden files out', function () {
    $this->post('/api/me/hosted-sites', ['name' => 'viteapp', 'file' => hostedZip([
        'app/package.json' => '{}',
        'app/src/main.jsx' => 'x',
        'app/index.html' => '<script src="/src/main.jsx"></script>',
        'app/dist/index.html' => hostedPage('Built'),
        'app/dist/assets/app.js' => 'console.log(1)',
        'app/dist/.env' => 'SECRET=1',
        'app/node_modules/x/index.js' => 'x',
    ])], ['Accept' => 'application/json'])->assertCreated();

    $live = $this->hostingFolder.'/viteapp/live';
    expect(File::get($live.'/index.html'))->toContain('Built')
        ->and(file_exists($live.'/assets/app.js'))->toBeTrue()
        ->and(file_exists($live.'/.env'))->toBeFalse()
        ->and(file_exists($live.'/package.json'))->toBeFalse();
});

it('says what is wrong with a bad upload and keeps the address free', function (array $files, string $words) {
    $answer = $this->post('/api/me/hosted-sites', ['name' => 'badone', 'file' => hostedZip($files)], ['Accept' => 'application/json'])->assertStatus(422);
    expect($answer->json('errors.file.0'))->toContain($words);
    expect(HostedSite::count())->toBe(0);
})->with([
    'not built' => [['package.json' => '{}', 'index.html' => '<script src="/src/main.jsx"></script>'], 'needs building'],
    'php' => [['index.html' => 'hi', 'mail.php' => '<?php'], 'Server code'],
    'no index' => [['about.html' => 'hi'], 'no index.html'],
    'escaping' => [['../evil.html' => 'x', 'index.html' => 'hi'], 'unsafe'],
]);

it('stops a zip that grows past the limit', function () {
    config(['hosting.max_bytes' => 100 * 1024]);
    $this->post('/api/me/hosted-sites', ['name' => 'bomb', 'file' => hostedZip(['index.html' => str_repeat('a', 500 * 1024)])], ['Accept' => 'application/json'])
        ->assertStatus(422);
    expect(is_dir($this->hostingFolder.'/bomb/v1'))->toBeFalse();
});

it('refuses React code pasted as a page', function () {
    $this->postJson('/api/me/hosted-sites', ['name' => 'reacty', 'code' => "import React from 'react';\nexport default function App() { return <div>Hi</div>; }"])
        ->assertStatus(422)->assertJsonValidationErrors('code');
});

it('guards addresses and keeps one person out of another\'s website', function () {
    foreach (['www', 'paystack-login', 'rez-lify', '-ab', 'ab'] as $name) {
        $this->postJson('/api/me/hosted-sites', ['name' => $name, 'code' => hostedPage('x')])->assertStatus(422)->assertJsonValidationErrors('name');
    }
    $id = $this->postJson('/api/me/hosted-sites', ['name' => 'mine', 'code' => hostedPage('x')])->assertCreated()->json('data.id');
    $this->getJson('/api/me/hosted-sites/check?name=mine')->assertJsonPath('data.free', false);

    Sanctum::actingAs(User::factory()->create(['email_verified_at' => now()]));
    $this->getJson("/api/me/hosted-sites/{$id}")->assertNotFound();
    $this->postJson("/api/me/hosted-sites/{$id}/take-down")->assertNotFound();
});

it('asks for a confirmed email before publishing', function () {
    Sanctum::actingAs(User::factory()->create(['email_verified_at' => null]));
    $this->postJson('/api/me/hosted-sites', ['name' => 'nomail', 'code' => hostedPage('x')])->assertForbidden();
});

it('takes a suspended person\'s website offline and brings it back', function () {
    $this->postJson('/api/me/hosted-sites', ['name' => 'susp', 'code' => hostedPage('x')])->assertCreated();
    $live = $this->hostingFolder.'/susp/live/index.html';
    $staff = User::factory()->create(['role' => 'admin']);

    app(UserModeration::class)->suspend($this->owner, $staff, 'Testing');
    expect(file_exists($live))->toBeFalse();
    app(UserModeration::class)->reinstate($this->owner->fresh(), $staff, 'Sorted');
    expect(file_exists($live))->toBeTrue();
});

it('takes reports from visitors', function () {
    $this->postJson('/api/me/hosted-sites', ['name' => 'fake', 'code' => hostedPage('x')])->assertCreated();
    $this->postJson('/api/hosted-reports', ['address' => 'https://fake.sites.rezlify.com/login', 'reason' => 'It copies my bank'])->assertCreated();
    $this->postJson('/api/hosted-reports', ['address' => 'nothing-here', 'reason' => 'It copies my bank'])->assertStatus(422);
    expect(HostedSite::first()->reports()->count())->toBe(1);
});

it('lets staff see reported websites and remove one, which the owner cannot undo', function () {
    $id = $this->postJson('/api/me/hosted-sites', ['name' => 'scam', 'code' => hostedPage('x')])->assertCreated()->json('data.id');
    $this->postJson('/api/hosted-reports', ['address' => 'scam', 'reason' => 'Asks for card details'])->assertCreated();
    $live = $this->hostingFolder.'/scam/live/index.html';
    $this->getJson('/api/admin/hosted-sites')->assertNotFound();

    Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
    $this->getJson('/api/admin/hosted-sites')->assertOk()->assertJsonPath('data.0.open_reports', 1)->assertJsonPath('data.0.owner.email', $this->owner->email);
    $this->postJson("/api/admin/hosted-sites/{$id}/remove", ['reason' => 'Fake login page'])->assertOk()->assertJsonPath('data.status', 'removed');
    expect(file_exists($live))->toBeFalse();

    Sanctum::actingAs($this->owner);
    $this->postJson("/api/me/hosted-sites/{$id}/versions", ['code' => hostedPage('y')])->assertForbidden();
    $this->postJson("/api/me/hosted-sites/{$id}/versions/1/restore")->assertForbidden();

    Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
    $this->postJson("/api/admin/hosted-sites/{$id}/allow")->assertOk();
    expect(file_exists($live))->toBeTrue();
});

it('removes the files when the account is closed', function () {
    $this->postJson('/api/me/hosted-sites', ['name' => 'closing', 'code' => hostedPage('x')])->assertCreated();
    App\Services\Hosting\Hosting::forget($this->owner);
    expect(is_dir($this->hostingFolder.'/closing'))->toBeFalse()->and(HostedSite::count())->toBe(0);
});

it('publishes a zip sent in pieces', function () {
    Illuminate\Support\Facades\Storage::fake('local');
    $body = file_get_contents(hostedZip(['index.html' => hostedPage('Pieces')])->getRealPath());
    $id = $this->postJson('/api/me/hosted-sites/uploads', ['name' => 'site.zip', 'size' => strlen($body)])
        ->assertCreated()->assertJsonPath('data.chunks', 1)->json('data.id');
    $this->call('PUT', "/api/me/hosted-sites/uploads/{$id}/0", [], [], [], ['HTTP_ACCEPT' => 'application/json'], $body)->assertOk();
    $this->postJson('/api/me/hosted-sites', ['name' => 'pieces', 'upload' => $id])->assertCreated()->assertJsonPath('data.versions.0.source', 'upload');
    expect(File::get($this->hostingFolder.'/pieces/live/index.html'))->toContain('Pieces');
    expect(Illuminate\Support\Facades\Storage::disk('local')->allFiles('hosted-uploads'))->toBe([]);
});

it('deletes a website for good and frees its address', function () {
    $id = $this->postJson('/api/me/hosted-sites', ['name' => 'bye', 'code' => hostedPage('x')])->assertCreated()->json('data.id');
    $this->postJson('/api/hosted-reports', ['address' => 'bye', 'reason' => 'Testing this'])->assertCreated();

    Sanctum::actingAs(User::factory()->create(['email_verified_at' => now()]));
    $this->deleteJson("/api/me/hosted-sites/{$id}")->assertNotFound();

    Sanctum::actingAs($this->owner);
    $this->deleteJson("/api/me/hosted-sites/{$id}")->assertOk()->assertJsonPath('data.deleted', true);
    expect(is_dir($this->hostingFolder.'/bye'))->toBeFalse()->and(HostedSite::count())->toBe(0);
    $this->getJson('/api/me/hosted-sites/check?name=bye')->assertJsonPath('data.free', true);
});

it('keeps a website Rezlify removed, even if its owner tries to delete it', function () {
    $id = $this->postJson('/api/me/hosted-sites', ['name' => 'kept', 'code' => hostedPage('x')])->assertCreated()->json('data.id');
    HostedSite::findOrFail($id)->forceFill(['removed_at' => now(), 'removed_reason' => 'Fake'])->save();
    $this->deleteJson("/api/me/hosted-sites/{$id}")->assertForbidden();
    expect(HostedSite::count())->toBe(1)->and(is_dir($this->hostingFolder.'/kept'))->toBeTrue();
});

it('says how big a website is once unzipped when it is over the limit', function () {
    config(['hosting.max_bytes' => 1024 * 1024]);
    $answer = $this->post('/api/me/hosted-sites', ['name' => 'heavy', 'file' => hostedZip(['index.html' => str_repeat('a', 2 * 1024 * 1024)])], ['Accept' => 'application/json'])
        ->assertStatus(422);
    expect($answer->json('errors.file.0'))->toBe('Your website is 2.0 MB after unzipping. The limit is 1 MB.');
});
