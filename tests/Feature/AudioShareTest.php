<?php

use App\Models\Site;
use App\Models\SiteAudio;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function asAudio(?User $user = null, string $status = 'ready', string $title = 'Sunday message'): SiteAudio
{
    Storage::fake('public');
    $user ??= User::factory()->create();

    if (! Site::query()->where('user_id', $user->id)->exists()) {
        $site = new Site(['template_key' => 'hearth', 'mode' => 'light', 'title' => 'Grace', 'name' => 'grace'.random_int(100, 999)]);
        $site->user_id = $user->id;
        $site->save();
    }

    $path = "users/{$user->id}/audio/01abcdefghjkmnpqrstvwxyz12/play.mp3";
    Storage::disk('public')->put($path, 'not really audio');

    $audio = new SiteAudio(['title' => $title, 'original_name' => 'x.m4a', 'original_path' => str_replace('play.mp3', 'original.m4a', $path), 'play_path' => $path, 'original_bytes' => 10, 'play_bytes' => 16, 'seconds' => 90, 'status' => $status]);
    $audio->user_id = $user->id;
    $audio->save();
    Sanctum::actingAs($user);

    return $audio;
}

it('gives a recording a link when its owner shares it, and the public page and download work', function () {
    $audio = asAudio();

    $token = $this->putJson("/api/me/site/audios/{$audio->id}/share", ['on' => true])->assertOk()->json('data.share_token');
    expect($token)->toMatch('/^[a-z0-9]{10}$/');

    $this->putJson("/api/me/site/audios/{$audio->id}/share", ['on' => true])->assertOk()->assertJsonPath('data.share_token', $token);

    $this->getJson("/api/public/audio/{$token}")->assertOk()->assertJsonPath('data.title', 'Sunday message')->assertJsonPath('data.seconds', 90);
    $this->get("/api/public/audio/{$token}/download")->assertOk();
});

it('stops sharing when the owner turns it off', function () {
    $audio = asAudio();
    $token = $this->putJson("/api/me/site/audios/{$audio->id}/share", ['on' => true])->json('data.share_token');

    $this->putJson("/api/me/site/audios/{$audio->id}/share", ['on' => false])->assertOk()->assertJsonPath('data.share_token', null);

    $this->getJson("/api/public/audio/{$token}")->assertNotFound();
    $this->get("/api/public/audio/{$token}/download")->assertNotFound();
});

it('does not let someone else share a recording', function () {
    $audio = asAudio();
    Sanctum::actingAs(User::factory()->create());

    $this->putJson("/api/me/site/audios/{$audio->id}/share", ['on' => true])->assertNotFound();
    expect($audio->fresh()->share_token)->toBeNull();
});

it('does not share a recording that is not ready', function () {
    $audio = asAudio(null, 'processing');

    $this->putJson("/api/me/site/audios/{$audio->id}/share", ['on' => true])->assertStatus(422);
});

it('keeps recordings private until they are shared, and refuses unknown links', function () {
    asAudio();

    $this->getJson('/api/public/audio/abcdefghij')->assertNotFound();
    $this->getJson('/api/public/audio/not-a-token')->assertNotFound();
});
