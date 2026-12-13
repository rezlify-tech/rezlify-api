<?php

use App\Models\SiteAudio;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');
});

function apAudio(string $status = 'ready', string $title = 'Walking in grace'): SiteAudio
{
    $owner = User::factory()->create();
    $path = "users/{$owner->id}/audio/01abcdefghjkmnpqrstvwxyz12/original.mp3";
    Storage::disk('public')->put($path, 'sound-bytes');
    $a = new SiteAudio(['title' => $title, 'original_name' => 'x.mp3', 'original_path' => $path, 'play_path' => $path, 'original_bytes' => 11, 'play_bytes' => 11, 'status' => $status]);
    $a->user_id = $owner->id;
    $a->save();

    return $a;
}

it('sends a ready message as a download named after its title', function () {
    $a = apAudio();
    $res = $this->get('/api/audio-download?'.http_build_query(['url' => 'https://cdn.example.com/'.$a->play_path, 'name' => 'Walking in grace: part 1']));

    $res->assertOk();
    expect($res->headers->get('content-disposition'))->toContain('attachment')->toContain('Walking in grace part 1.mp3');
});

it('uses the recording title when no name is given', function () {
    $a = apAudio();
    $res = $this->get('/api/audio-download?url='.urlencode('https://cdn.example.com/storage/'.$a->play_path))->assertOk();
    expect($res->headers->get('content-disposition'))->toContain('Walking in grace.mp3');
});

it('does not send a recording that is not ready, or an address we do not know', function () {
    $a = apAudio('processing');
    $this->get('/api/audio-download?url='.urlencode('https://x.test/'.$a->play_path))->assertNotFound();
    $this->get('/api/audio-download?url='.urlencode('https://x.test/users/1/audio/abc/original.mp3'))->assertNotFound();
    $this->get('/api/audio-download?url='.urlencode('https://x.test/../../.env'))->assertNotFound();
    $this->get('/api/audio-download')->assertNotFound();
});
