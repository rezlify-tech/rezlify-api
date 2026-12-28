<?php

use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function sabFake(array $brief, array $layout): void
{
    config(['eventai.groq_key' => 'test-key', 'pexels.key' => null, 'pixabay.key' => null]);
    Http::fake(['api.groq.com/*' => Http::sequence()
        ->push(['choices' => [['message' => ['content' => json_encode($brief)]]]])
        ->push(['choices' => [['message' => ['content' => json_encode($layout)]]]])]);
}

function sabDesigns(): array
{
    return ['studio' => [
        'types' => ['hero', 'pricing', 'about', 'reviews', 'booking', 'faq', 'contact', 'text'],
        'variants' => ['hero' => ['split', 'centered'], 'pricing' => ['list'], 'faq' => ['list'], 'booking' => ['form'], 'reviews' => ['cards']],
        'new' => [],
    ]];
}

it('builds a new draft from a description, with only what was typed', function () {
    Sanctum::actingAs($user = User::factory()->create());
    sabFake(
        ['business_kind' => 'company', 'template_key' => 'mall', 'mode' => 'light', 'accent' => '#FFEE00', 'title' => 'Ada Hair', 'phone' => '0803 123 4567', 'email' => 'made@up.com'],
        ['pages' => [
            ['key' => 'home', 'sections' => [['ref' => 's1', 'look' => 'centered'], ['ref' => 's3'], ['ref' => 's6'], ['ref' => 's7', 'look' => 'nonsense']]],
            ['key' => 'prices', 'title' => 'Prices', 'sections' => [['type' => 'faq'], ['type' => 'stats']]],
        ]],
    );

    $this->postJson('/api/me/site/ai-build', [
        'description' => 'Ada Hair, a salon in Akure. Call 0803 123 4567 to book.',
        'designs' => sabDesigns(),
    ])->assertCreated()->assertJsonPath('design', 'Studio')->assertJsonPath('remaining', 2);

    $site = Site::query()->where('user_id', $user->id)->sole();
    expect($site->title)->toBe('Ada Hair')
        ->and($site->published_at)->toBeNull()
        ->and($site->contact)->toBe(['phone' => '0803 123 4567'])
        ->and($site->colors['accent'])->not->toBe('#FFEE00')
        ->and($site->colors['button'])->toBe($site->colors['accent'])
        ->and($site->colors['button_text'])->toBeIn(['#FFFFFF', '#111111']);

    $home = $site->pages()->where('key', 'home')->sole()->sections()->orderBy('position')->get();
    // Every part the design starts with is kept, in its order.
    expect($home->pluck('type')->all())->toBe(['hero', 'stats', 'pricing', 'about', 'steps', 'reviews', 'booking'])
        ->and($home[0]->variant)->toBe('centered')
        ->and($home[6]->variant)->toBe('form')
        ->and((bool) $home[5]->is_visible)->toBeFalse();

    $menu = $site->pages()->where('show_in_menu', true)->orderBy('position')->pluck('key')->all();
    // All of the design's own pages, and the one the AI planned.
    expect($menu)->toBe(['home', 'services', 'about', 'gallery', 'team', 'reviews', 'book', 'prices', 'contact']);
});

it('asks for more words, and makes nothing', function () {
    Sanctum::actingAs(User::factory()->create());
    sabFake([], []);

    $this->postJson('/api/me/site/ai-build', ['description' => 'a website', 'designs' => sabDesigns()])->assertStatus(422);
    expect(Site::query()->count())->toBe(0);
});

it('writes the words with Groq, category names included', function () {
    Sanctum::actingAs($user = User::factory()->create());
    config(['eventai.groq_key' => 'test-key']);
    Http::fake(['api.groq.com/*' => function ($request) {
        preg_match_all('/^\s*(f\d+) \(/m', $request->data()['messages'][0]['content'], $ids);
        $fields = array_map(fn ($id) => ['id' => $id, 'text' => 'Fresh words'], $ids[1]);

        return Http::response(['choices' => [['message' => ['content' => json_encode(['fields' => $fields])]]]]);
    }]);

    $site = new Site(['template_key' => 'mall', 'mode' => 'light', 'title' => 'Ada Stores']);
    $site->user_id = $user->id;
    $site->save();
    $site->pages()->create(['key' => 'home', 'slug' => '', 'title' => 'Home', 'position' => 0]);
    \App\Support\SiteStarter::seed($site);

    $this->postJson('/api/me/site/ai-fill', ['description' => 'We sell home goods and clothes in Akure.'])->assertOk();

    $categories = $site->sections()->where('type', 'categories')->firstOrFail();
    expect($categories->content['items'][0]['name'])->toBe('Fresh words');
});

it('finishes a new website: words written, hints gone', function () {
    Sanctum::actingAs($user = User::factory()->create());
    config(['eventai.groq_key' => 'test-key', 'pexels.key' => null, 'pixabay.key' => null]);
    Http::fake(['api.groq.com/*' => function ($request) {
        preg_match_all('/^\\s*(f\\d+) \\(/m', $request->data()['messages'][0]['content'], $ids);
        $fields = array_map(fn ($id) => ['id' => $id, 'text' => 'Fresh words'], $ids[1]);

        return Http::response(['choices' => [['message' => ['content' => json_encode(['fields' => $fields])]]]]);
    }]);

    $site = new Site(['template_key' => 'studio', 'mode' => 'light', 'title' => 'Ada Hair']);
    $site->user_id = $user->id;
    $site->save();
    $site->pages()->create(['key' => 'home', 'slug' => '', 'title' => 'Home', 'position' => 0]);
    \App\Support\SiteStarter::seed($site);
    $body = ['description' => 'Ada Hair is a salon in Akure for busy women.', 'step' => 'words'];

    $this->postJson('/api/me/site/ai-finish', $body)->assertStatus(409);
    \Illuminate\Support\Facades\Cache::put("site-built:{$site->id}", 'salon', 600);
    $this->postJson('/api/me/site/ai-finish', $body)->assertOk();

    foreach ($site->sections()->where('site_sections.is_visible', true)->get() as $section) {
        if (! in_array($section->type, ['events', 'sermons'], true)) {
            expect(json_encode($section->content))->not->toMatch('/\\[[A-Za-z@5]/');
        }
    }
});

it('adds pages until there are as many as asked for', function () {
    $plan = app(\App\Services\Ai\SiteBuilderPlan::class);
    expect($plan->pagesAsked('A tech company website with at least 10 pages.'))->toBe(10)
        ->and($plan->pagesAsked('A website for my salon.'))->toBe(0);

    $design = ['types' => ['hero', 'pricing', 'about', 'gallery', 'steps', 'faq', 'booking', 'contact', 'cta', 'text']];
    $pages = $plan->pad(['pages' => [['key' => 'home', 'sections' => [['ref' => 's1']]]]], $design, 10)['pages'];

    expect($pages)->toHaveCount(10);
});

it('puts Pixabay photos in the picture boxes', function () {
    Sanctum::actingAs($user = User::factory()->create());
    \Illuminate\Support\Facades\Storage::fake('public');
    config(['pixabay.key' => 'test-key', 'pexels.key' => null]);

    $image = imagecreatetruecolor(40, 30);
    ob_start();
    imagejpeg($image);
    $jpeg = (string) ob_get_clean();
    Http::fake([
        'pixabay.com/api*' => Http::response(['totalHits' => 1, 'hits' => [['id' => 7, 'largeImageURL' => 'https://pixabay.com/get/a.jpg']]]),
        'pixabay.com/get/*' => Http::response($jpeg),
    ]);

    $site = new Site(['template_key' => 'studio', 'mode' => 'light', 'title' => 'Radius']);
    $site->user_id = $user->id;
    $site->save();
    $page = $site->pages()->create(['key' => 'home', 'slug' => '', 'title' => 'Home', 'position' => 0]);
    $section = $page->sections()->create(['type' => 'about', 'variant' => 'split', 'position' => 0, 'content' => ['title' => 'About', 'photo' => ''], 'settings' => []]);

    \Illuminate\Support\Facades\Cache::put("site-built:{$site->id}", 'office', 600);
    \Illuminate\Support\Facades\Cache::put("site-pictures:{$site->id}", ['boxes' => [['search' => 'office', 'count' => 1, 'wide' => true, 'targets' => [[$section->id, 'photo']]]], 'used' => [], 'urls' => []], 600);

    $this->postJson('/api/me/site/ai-finish', ['description' => 'Radius builds software for businesses.', 'step' => 'pictures'])
        ->assertOk()->assertJsonPath('count', 1)->assertJsonPath('more', false);

    expect($section->fresh()->content['photo'])->toContain('sites/');
});
