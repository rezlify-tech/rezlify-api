<?php

use App\Models\Site;
use App\Models\User;
use App\Services\Ai\SiteGuide;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** Every kind of section, as an up-to-date website screen sends them. */
function sgDesign(): array
{
    $types = \App\Support\SiteSectionTypes::TYPES;

    return ['types' => $types, 'variants' => array_fill_keys($types, ['default', 'two', 'three']), 'new' => [
        'faq' => ['title' => 'Questions', 'items' => [['q' => 'Your question', 'a' => 'Your answer']]],
        'news' => ['title' => 'News', 'intro' => '', 'items' => [['title' => '', 'summary' => '', 'photo' => '']]],
        'hours' => ['title' => 'Opening hours', 'items' => [['day' => 'Monday to Friday', 'time' => '9:00 AM to 5:00 PM']]],
    ]];
}

function sgBuild(array $brief, array $pages, string $description, ?array &$prompts = null): Site
{
    Sanctum::actingAs($user = User::factory()->create());
    config(['eventai.groq_key' => 'test-key', 'pexels.key' => null, 'pixabay.key' => null]);
    $answers = [$brief, ['pages' => $pages]];
    $prompts = [];
    Http::fake(['api.groq.com/*' => function ($request) use (&$answers, &$prompts) {
        $prompts[] = $request->data()['messages'][0]['content'];

        return Http::response(['choices' => [['message' => ['content' => json_encode(array_shift($answers))]]]]);
    }]);

    test()->postJson('/api/me/site/ai-build', ['description' => $description, 'designs' => ['tech' => sgDesign(), 'studio' => sgDesign(), 'hearth' => sgDesign()]])->assertCreated();

    return Site::query()->where('user_id', $user->id)->sole();
}

function sgBrief(string $type = 'school'): array
{
    return ['business_kind' => 'shop', 'site_type' => $type, 'template_key' => 'tech', 'mode' => 'light', 'accent' => '#0A7A55', 'title' => 'Bright Field'];
}

it('knows which parts each kind of website has, and offers those', function () {
    $design = sgDesign();
    $school = SiteGuide::choices('school', $design, ['hero'], 'A school in Akure.');
    expect($school)->toContain('- downloads:')->toContain('- careers:')->toContain('- news:')
        ->not->toContain('- menu:')->not->toContain('- sale:')->not->toContain('- listings:');

    expect(SiteGuide::choices('restaurant', $design, [], 'A kitchen.'))->toContain('- menu:')->toContain('- hours:')->not->toContain('- careers:');
    expect(SiteGuide::choices('property', $design, [], 'We let flats.'))->toContain('- listings:');
    // Asked for by name, so offered even though that kind of website does not usually have it.
    expect(SiteGuide::choices('restaurant', $design, [], 'A kitchen with videos of our cooking.'))->toContain('- video:');
    // Every kind of section the owner may add by hand, the AI may add too (forms and event sign-ups are the owner's own).
    foreach (\App\Support\SiteSectionTypes::TYPES as $type) {
        expect(SiteGuide::mayAdd($type))->toBe(! in_array($type, ['rsvp', 'form', 'footer'], true));
    }
});

it('gives six pages by default, each with something on it', function () {
    $site = sgBuild(sgBrief(), [
        ['key' => 'home', 'sections' => [['ref' => 's1'], ['type' => 'about'], ['type' => 'services'], ['type' => 'team'], ['type' => 'faq'], ['type' => 'contact']]],
        ['key' => 'news', 'title' => 'News', 'sections' => [['type' => 'news'], ['type' => 'cta']]],
    ], 'Bright Field is a school in Akure for children aged three to eleven.', $prompts);

    expect($prompts[0])->toContain('site_type');
    expect($prompts[1])->toContain('- downloads:')->toContain('Return 6 to 8 pages');

    $shown = $site->pages()->where('is_visible', true)->pluck('key')->all();
    expect(count($shown))->toBeGreaterThanOrEqual(6)->and($shown)->not->toContain('news');
    // The news page is ready, but waits for real news.
    $news = $site->pages()->where('key', 'news')->sole();
    expect((bool) $news->is_visible)->toBeFalse()
        ->and((bool) $news->sections()->where('type', 'news')->sole()->is_visible)->toBeFalse();
    // Who works there is the owner's to say.
    $home = $site->pages()->where('key', 'home')->sole();
    expect((bool) $home->sections()->where('type', 'team')->sole()->is_visible)->toBeFalse();
    // There is always a way to get in touch, though the AI's plan had no contact page.
    expect($shown)->toContain('contact');
    expect($site->pages()->where('show_in_menu', true)->orderBy('position')->pluck('key')->last())->toBe('contact');
});

it('still shows a full home page when the plan is mostly things only the owner has', function () {
    $site = sgBuild(sgBrief('company'), [
        ['key' => 'home', 'sections' => [['ref' => 's1'], ['type' => 'team'], ['type' => 'news'], ['type' => 'listings']]],
    ], 'Bright Field helps small businesses in Akure keep their books.');

    $home = $site->pages()->where('key', 'home')->sole()->sections()->get();
    expect($home->where('is_visible', true)->count())->toBeGreaterThanOrEqual(4);
    // Empty boxes are kept as empty words, not as nothing.
    expect(json_encode($home->firstWhere('type', 'news')->content))->not->toContain('null');
});

it('never puts sample books, prices or meeting times on a new church website', function () {
    $site = sgBuild(['business_kind' => 'church', 'site_type' => 'church', 'template_key' => 'hearth', 'mode' => 'light', 'accent' => '#0A7A55', 'title' => 'Grace House'], [
        ['key' => 'home', 'sections' => [['ref' => 's1'], ['type' => 'books'], ['type' => 'ministries'], ['type' => 'about'], ['type' => 'contact']]],
    ], 'Grace House is a church in Akure that welcomes families.');

    $shown = $site->pages()->where('is_visible', true)->with('sections')->get()->flatMap->sections
        ->filter(fn ($s) => $s->is_visible && in_array($s->type, ['books', 'ministries', 'sermons', 'events', 'reviews'], true));
    expect($shown)->toHaveCount(0);
});

it('asks for new words when a part is used on a second page', function () {
    $site = sgBuild(sgBrief('company'), [
        ['key' => 'home', 'sections' => [['ref' => 's1'], ['type' => 'faq'], ['type' => 'contact']]],
        ['key' => 'help', 'title' => 'Help', 'sections' => [['type' => 'faq'], ['type' => 'cta']]],
    ], 'Bright Field helps small businesses in Akure keep their books.');

    $asked = fn (string $key) => $site->pages()->where('key', $key)->sole()->sections()->where('type', 'faq')->sole()->content['items'][0]['q'];
    expect($asked('help'))->toContain('Help page')->not->toBe($asked('home'));
});

it('respects the number of pages the owner asks for', function () {
    $plan = app(\App\Services\Ai\SiteBuilderPlan::class);
    expect($plan->pagesAsked('I want a one page website for my salon.'))->toBe(1)
        ->and($plan->pagesAsked('A landing page for our new app.'))->toBe(1)
        ->and($plan->pagesAsked('Give me three pages.'))->toBe(3)
        ->and($plan->pagesAsked('At least 9 pages please.'))->toBe(9)
        ->and($plan->pagesAsked('We print one hundred pages a day.'))->toBe(0);
});

it('finds photos for a picture box that starts as a list of empty places', function () {
    Sanctum::actingAs($user = User::factory()->create());
    \Illuminate\Support\Facades\Storage::fake('public');
    config(['eventai.groq_key' => 'test-key', 'pexels.key' => null, 'pixabay.key' => 'test-key']);
    $image = imagecreatetruecolor(40, 30);
    ob_start();
    imagejpeg($image);
    $jpg = ob_get_clean();
    Http::fake(function ($request) use ($jpg) {
        if (str_contains($request->url(), 'api.groq.com')) {
            return Http::response(['choices' => [['message' => ['content' => json_encode(['fields' => [], 'pictures' => []])]]]]);
        }
        if (str_contains($request->url(), 'pixabay.com/api')) {
            return Http::response(['hits' => array_map(fn (int $i) => ['id' => $i, 'webformatURL' => "https://pixabay.com/i/{$i}.jpg", 'largeImageURL' => "https://pixabay.com/i/{$i}.jpg", 'previewURL' => "https://pixabay.com/i/{$i}.jpg", 'imageWidth' => 1600, 'imageHeight' => 1000, 'tags' => 'salon', 'user' => 'x', 'pageURL' => 'https://pixabay.com/x'], range(1, 8)), 'totalHits' => 8]);
        }

        return Http::response($jpg, 200, ['Content-Type' => 'image/jpeg']);
    });

    $site = new Site(['template_key' => 'salon', 'mode' => 'light', 'title' => 'Ada Hair']);
    $site->user_id = $user->id;
    $site->save();
    $page = $site->pages()->create(['key' => 'home', 'slug' => '', 'title' => 'Home', 'position' => 0]);
    $hero = $page->sections()->create(['type' => 'hero', 'variant' => 'slides', 'position' => 0, 'content' => ['headline' => 'Look your best', 'photos' => ['', '', '']], 'settings' => []]);
    \Illuminate\Support\Facades\Cache::put("site-built:{$site->id}", 'salon', 600);
    $body = ['description' => 'Ada Hair is a salon in Akure for busy women.', 'design' => ['slots' => ['hero' => ['slides' => [['key' => 'photos', 'many' => true]]]]]];

    $this->postJson('/api/me/site/ai-finish', $body + ['step' => 'words']);
    \Illuminate\Support\Facades\Cache::put("site-pictures:{$site->id}", \Illuminate\Support\Facades\Cache::get("site-pictures:{$site->id}") ?? ['boxes' => [], 'used' => [], 'urls' => []], 600);
    $this->postJson('/api/me/site/ai-finish', $body + ['step' => 'pictures'])->assertOk();

    expect(array_filter($hero->fresh()->content['photos']))->toHaveCount(3);
});
