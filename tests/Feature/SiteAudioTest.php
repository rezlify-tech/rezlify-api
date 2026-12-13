<?php

use App\Models\SiteAudio;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
    $this->owner = User::factory()->create();
    Sanctum::actingAs($this->owner);
});

/** Sends a file the way the web app does: start, the pieces, then complete. */
/** Bytes that always look like an MP3 to the file-type check (random bytes sometimes look like something else, so a test using them fails now and then). */
function audioBytes(int $length): string
{
    return str_pad("ID3\x03\x00\x00\x00\x00\x00\x00", $length, "\x00");
}

function audioUp($t, string $name, string $bytes, ?string $title = null)
{
    $start = $t->postJson('/api/me/site/audios/uploads', ['name' => $name, 'size' => strlen($bytes), 'title' => $title])->assertCreated()->json('data');
    foreach (str_split($bytes, $start['chunk_size']) as $i => $piece) {
        $t->call('PUT', "/api/me/site/audios/uploads/{$start['id']}/{$i}", [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], $piece)->assertOk();
    }

    return $t->postJson("/api/me/site/audios/uploads/{$start['id']}/complete");
}

it('takes an mp3 in pieces and has it ready to play at once', function () {
    $bytes = audioBytes(7 * 1024 * 1024); // three pieces

    $res = audioUp($this, 'Sunday message.mp3', $bytes)->assertCreated();

    expect($res->json('data.status'))->toBe('ready')
        ->and($res->json('data.title'))->toBe('Sunday message')
        ->and($res->json('data.url'))->not->toBeNull()
        ->and($res->json('data.has_original'))->toBeFalse();
    $audio = SiteAudio::first();
    Storage::disk('public')->assertExists($audio->original_path);
    expect(Storage::disk('public')->size($audio->original_path))->toBe(strlen($bytes));
    // The leftover pieces are cleaned away.
    expect(Storage::disk('local')->allFiles('audio-uploads'))->toBe([]);
});

it('lists a person\'s recordings with how much room is used', function () {
    audioUp($this, 'a.mp3', audioBytes(5000), 'First')->assertCreated();
    audioUp($this, 'b.m4a', audioBytes(6000), 'Second')->assertCreated();

    $res = $this->getJson('/api/me/site/audios')->assertOk();
    expect(array_column($res->json('data'), 'title'))->toBe(['Second', 'First'])
        ->and($res->json('meta.used_bytes'))->toBe(11000)
        ->and($res->json('meta.max_bytes'))->toBe(100 * 1024 * 1024);
});

it('refuses a file that is not sound, one that is too big, and a full library', function () {
    $this->postJson('/api/me/site/audios/uploads', ['name' => 'notes.pdf', 'size' => 1000])->assertStatus(422)->assertJsonValidationErrors('name');
    $this->postJson('/api/me/site/audios/uploads', ['name' => 'big.mp3', 'size' => 101 * 1024 * 1024])->assertStatus(422)->assertJsonValidationErrors('size');

    $audio = new SiteAudio(['title' => 'Old', 'original_bytes' => SiteAudio::QUOTA_BYTES - 500, 'status' => 'ready']);
    $audio->user_id = $this->owner->id;
    $audio->save();
    $this->postJson('/api/me/site/audios/uploads', ['name' => 'more.mp3', 'size' => 1000])->assertStatus(422)->assertJsonValidationErrors('size');
});

it('refuses a piece of the wrong size and a finish with a piece missing', function () {
    $start = $this->postJson('/api/me/site/audios/uploads', ['name' => 'a.mp3', 'size' => 4 * 1024 * 1024])->assertCreated()->json('data');
    expect($start['chunks'])->toBe(2);

    $this->call('PUT', "/api/me/site/audios/uploads/{$start['id']}/0", [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], 'short')->assertStatus(422);
    $this->postJson("/api/me/site/audios/uploads/{$start['id']}/complete")->assertStatus(422);
});

it('refuses a file that says it is sound but is a web page', function () {
    audioUp($this, 'trick.mp3', '<html><body>hello</body></html>'.str_repeat(' ', 100))->assertStatus(422);
    expect(SiteAudio::count())->toBe(0);
});

it('renames, downloads and deletes a recording, and only its owner can', function () {
    $bytes = audioBytes(3000);
    $id = audioUp($this, 'talk.mp3', $bytes, 'Talk')->json('data.id');

    $this->patchJson("/api/me/site/audios/$id", ['title' => 'Faith that works'])->assertOk()->assertJsonPath('data.title', 'Faith that works');
    $this->get("/api/me/site/audios/$id/download")->assertOk()->assertHeader('content-disposition');

    $stranger = User::factory()->create();
    Sanctum::actingAs($stranger);
    $this->getJson("/api/me/site/audios/$id")->assertNotFound();
    $this->patchJson("/api/me/site/audios/$id", ['title' => 'x'])->assertNotFound();
    $this->deleteJson("/api/me/site/audios/$id")->assertNotFound();

    Sanctum::actingAs($this->owner);
    $path = SiteAudio::find($id)->original_path;
    $this->deleteJson("/api/me/site/audios/$id")->assertOk();
    Storage::disk('public')->assertMissing($path);
    expect(SiteAudio::count())->toBe(0);
});

it('keeps pieces of one person apart from another', function () {
    $start = $this->postJson('/api/me/site/audios/uploads', ['name' => 'a.mp3', 'size' => 1000])->assertCreated()->json('data');

    Sanctum::actingAs(User::factory()->create());
    $this->call('PUT', "/api/me/site/audios/uploads/{$start['id']}/0", [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], str_repeat('a', 1000))->assertNotFound();
});
