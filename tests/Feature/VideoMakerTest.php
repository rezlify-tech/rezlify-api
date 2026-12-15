<?php

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** The writing service, pretended. $reply is what it answers to a script request. */
function vmFake(array $reply): void
{
    Cache::flush();
    config(['bookwriter.provider' => 'mistral', 'bookwriter.mistral_key' => 'test-key']);
    $GLOBALS['vm_reply'] = $reply;
    Http::fake(fn (Request $r) => Http::response(['choices' => [['message' => ['content' => json_encode($GLOBALS['vm_reply'])]]]]));
}

function vmScenes(int $n): array
{
    return array_map(fn ($i) => ['text' => "Line number {$i} of the video", 'search' => "scene {$i} city"], range(1, $n));
}

function vmAsk(array $over = [])
{
    return test()->postJson('/api/me/videos/script', array_merge(['kind' => 'tip', 'prompt' => '3 ways to save money as a student', 'length' => 30], $over));
}

it('writes the scenes of a video and shares the time between them', function () {
    vmFake(['title' => 'Save as a student', 'reference' => '', 'scenes' => vmScenes(6), 'end' => 'Follow for more']);
    Sanctum::actingAs(User::factory()->create());

    $r = vmAsk()->assertOk();

    expect($r->json('data.scenes'))->toHaveCount(6)
        ->and($r->json('data.scenes.0'))->toMatchArray(['text' => 'Line number 1 of the video', 'search' => 'scene 1 city', 'seconds' => 4.5])
        ->and($r->json('data.title'))->toBe('Save as a student')
        ->and($r->json('data.end'))->toBe('Follow for more');
});

it('puts the King James words into a scripture video, never the AI\'s own', function () {
    vmFake(['title' => 'He loved us', 'reference' => 'John 3:16', 'scenes' => vmScenes(3), 'end' => 'Be encouraged']);
    Sanctum::actingAs(User::factory()->create());

    $r = vmAsk(['kind' => 'scripture', 'prompt' => 'Encouragement about God\'s love'])->assertOk();

    expect($r->json('data.scenes.0.text'))->toContain('For God so loved the world')
        ->and($r->json('data.scenes.0.by'))->toBe('John 3:16 (KJV)')
        ->and($r->json('data.scenes'))->toHaveCount(4);
});

it('asks for another try when the verse cannot be found', function () {
    vmFake(['title' => 'x', 'reference' => 'Nowhere 99:99', 'scenes' => vmScenes(3), 'end' => '']);
    Sanctum::actingAs(User::factory()->create());

    vmAsk(['kind' => 'scripture'])->assertStatus(422)->assertJsonValidationErrors(['prompt']);
});

it('says so when the idea is one it will not write', function () {
    vmFake(['refuse' => 'We cannot make a video on that.']);
    Sanctum::actingAs(User::factory()->create());

    vmAsk()->assertStatus(422)->assertJsonPath('errors.prompt.0', 'We cannot make a video on that.');
});

it('limits the videos a person can ask for in a day, and can be switched off', function () {
    vmFake(['title' => 'T', 'reference' => '', 'scenes' => vmScenes(6), 'end' => '']);
    Sanctum::actingAs(User::factory()->create());

    Setting::set('video_ai_daily_person', 2);
    vmAsk()->assertOk();
    vmAsk()->assertOk();
    vmAsk()->assertStatus(422)->assertJsonValidationErrors(['prompt']);

    Setting::set('video_ai_daily_person', 0);
    vmAsk()->assertStatus(503);
});

it('needs a sign-in, a known kind and enough of an idea', function () {
    vmFake(['title' => 'T', 'reference' => '', 'scenes' => vmScenes(6), 'end' => '']);
    vmAsk()->assertUnauthorized();

    Sanctum::actingAs(User::factory()->create());
    vmAsk(['kind' => 'nonsense'])->assertStatus(422)->assertJsonValidationErrors(['kind']);
    vmAsk(['prompt' => 'short'])->assertStatus(422)->assertJsonValidationErrors(['prompt']);
    vmAsk(['length' => 45])->assertStatus(422)->assertJsonValidationErrors(['length']);
});

it('finds stock clips with their pictures and files', function () {
    config(['pixabay.key' => 'k', 'pixabay.base_url' => 'https://pixabay.com/api/']);
    Cache::flush();
    Http::fake(['pixabay.com/api/videos/*' => Http::response([
        'totalHits' => 30,
        'hits' => [
            ['id' => 9, 'pageURL' => 'https://pixabay.com/videos/x-9/', 'tags' => 'bread, bakery', 'duration' => 12, 'user' => 'Ada', 'videos' => ['medium' => ['url' => 'https://cdn.pixabay.com/video/9.mp4', 'width' => 1280, 'height' => 720, 'thumbnail' => 'https://cdn.pixabay.com/video/9.jpg']]],
            ['id' => 10, 'videos' => ['medium' => ['url' => 'https://cdn.pixabay.com/video/10.mp4']]],
        ],
    ])]);
    Sanctum::actingAs(User::factory()->create());

    $r = test()->getJson('/api/me/videos/clips?q=bakery')->assertOk();

    expect($r->json('data'))->toHaveCount(1)
        ->and($r->json('data.0'))->toMatchArray(['id' => 9, 'url' => 'https://cdn.pixabay.com/video/9.mp4', 'thumb' => 'https://cdn.pixabay.com/video/9.jpg', 'duration' => 12, 'photographer' => 'Ada'])
        ->and($r->json('has_more'))->toBeTrue();
    Http::assertSent(fn ($req) => str_contains($req->url(), '/videos/') && $req['q'] === 'bakery' && $req['key'] === 'k');
});

it('says so when stock clips are not switched on', function () {
    config(['pixabay.key' => null]);
    Sanctum::actingAs(User::factory()->create());

    test()->getJson('/api/me/videos/clips')->assertStatus(503);
});
