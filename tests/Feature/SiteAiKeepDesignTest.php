<?php

use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** Builds a church website on Hearth with an AI that asks for very little, and returns what was built and what it was told. */
function skdBuild(string $description): array
{
    Sanctum::actingAs($user = User::factory()->create());
    config(['eventai.groq_key' => 'test-key', 'pexels.key' => null, 'pixabay.key' => null]);
    $brief = ['business_kind' => 'church', 'template_key' => 'hearth', 'mode' => 'dark', 'title' => 'Grace Chapel'];
    $layout = ['pages' => [
        ['key' => 'home', 'sections' => [['ref' => 's1'], ['ref' => 's2'], ['ref' => 's3'], ['type' => 'text']]],
    ]];
    $told = [];
    Http::fake(['api.groq.com/*' => function ($request) use ($brief, $layout, &$told) {
        $told[] = $request->data()['messages'][0]['content'];

        return Http::response(['choices' => [['message' => ['content' => json_encode(count($told) === 1 ? $brief : $layout)]]]]);
    }]);
    $types = [
        'hero', 'steps', 'services', 'about', 'sermons', 'books', 'events', 'ministries', 'team', 'gallery', 'give', 'booking',
        'reviews', 'faq', 'cta', 'signup', 'map', 'contact', 'text',
    ];
    test()->postJson('/api/me/site/ai-build', [
        'description' => $description,
        'designs' => ['hearth' => ['types' => $types, 'variants' => [], 'new' => []]],
    ])->assertCreated();

    return [Site::query()->where('user_id', $user->id)->sole(), $told];
}

it('keeps every page and section of the design, however few the AI lists', function () {
    [$site, $told] = skdBuild('Grace Chapel is a church in Akure. We meet on Sundays.');

    $home = $site->pages()->where('key', 'home')->sole()->sections()->orderBy('position')->pluck('type')->all();
    // The sixteen parts of the design, and the words the AI added above the closing ones.
    expect(count($home))->toBe(17)
        ->and($home)->toContain('text', 'sermons', 'events', 'faq', 'signup')
        ->and($site->pages()->whereIn('key', ['home', 'about', 'messages', 'groups', 'events', 'give', 'visit'])->count())->toBe(7)
        ->and($told[1])->toContain('keeps every page and section');
});

it('does not hand all of the design to someone who asked for one page', function () {
    [$site, $told] = skdBuild('A one page website for Grace Chapel, a church in Akure.');

    expect($site->pages()->where('show_in_menu', true)->pluck('key')->all())->toBe(['home'])
        ->and($told[1])->not->toContain('keeps every page and section');
});
