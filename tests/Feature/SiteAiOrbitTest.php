<?php

use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('asks again for sample sentences the AI skipped on an Orbit website', function () {
    Sanctum::actingAs($user = User::factory()->create());
    config(['eventai.groq_key' => 'test-key', 'pexels.key' => null, 'pixabay.key' => null]);
    $asked = [];
    Http::fake(['api.groq.com/*' => function ($request) use (&$asked) {
        $prompt = $request->data()['messages'][0]['content'];
        preg_match_all('/^\s*(f\d+) \(/m', $prompt, $ids);
        // The first answer skips every box; the second writes what is asked for again.
        $asked[] = count($ids[1]);
        $fields = count($asked) === 1 ? [] : array_map(fn ($id) => ['id' => $id, 'text' => 'Fresh words for this business'], $ids[1]);
        expect($prompt)->not->toContain('We turn research into solutions');

        return Http::response(['choices' => [['message' => ['content' => json_encode(['fields' => $fields])]]]]);
    }]);

    $site = new Site(['template_key' => 'orbit', 'mode' => 'light', 'title' => 'Radius']);
    $site->user_id = $user->id;
    $site->save();
    $page = $site->pages()->create(['key' => 'home', 'slug' => '', 'title' => 'Home', 'position' => 0]);
    $section = $page->sections()->create(['type' => 'text', 'variant' => 'statement', 'position' => 0, 'content' => ['text' => 'We turn research into solutions, and craft thoughtful websites.'], 'settings' => []]);
    \Illuminate\Support\Facades\Cache::put("site-built:{$site->id}", 'office', 600);

    $this->postJson('/api/me/site/ai-finish', ['description' => 'Radius builds websites for businesses in Akure.', 'step' => 'words'])->assertOk();

    expect($asked)->toHaveCount(2)
        ->and($section->fresh()->content['text'])->toBe('Fresh words for this business');
});

it('builds a company website with Orbit, whole even when the AI leaves things out', function () {
    Sanctum::actingAs($user = User::factory()->create());
    config(['eventai.groq_key' => 'test-key', 'pexels.key' => null, 'pixabay.key' => null]);
    $reply = fn (array $answer) => ['choices' => [['message' => ['content' => json_encode($answer)]]]];
    Http::fake(['api.groq.com/*' => Http::sequence()
        ->push($reply(['business_kind' => 'company', 'template_key' => 'mall', 'mode' => 'light', 'accent' => '#0A7A55', 'title' => 'Radius Tech']))
        ->push($reply(['pages' => [['key' => 'home', 'sections' => [['ref' => 's1'], ['ref' => 's2'], ['ref' => 's3']]]]]))]);

    $this->postJson('/api/me/site/ai-build', [
        'description' => 'Radius Tech builds websites and apps for businesses in Akure.',
        'designs' => ['orbit' => [
            'types' => ['hero', 'logos', 'about', 'services', 'steps', 'faq', 'contact', 'cta', 'text', 'signup'],
            'variants' => [
                'hero' => ['slides'], 'about' => ['feature', 'rows', 'split', 'intro', 'screens'], 'services' => ['titled', 'showcase'], 'logos' => ['strip'], 'steps' => ['photos'],
                'faq' => ['lift'], 'contact' => ['card'], 'cta' => ['photo', 'centered'], 'text' => ['statement', 'lead'], 'signup' => ['footer'],
            ],
            'new' => [],
        ]],
    ])->assertCreated()->assertJsonPath('design', 'Orbit');

    $site = Site::query()->where('user_id', $user->id)->sole();
    expect($site->template_key)->toBe('orbit')
        ->and($site->pages()->where('show_in_menu', true)->orderBy('position')->pluck('key')->all())->toBe(['home', 'what-we-do', 'solutions', 'how-we-work', 'about'])
        ->and((bool) $site->pages()->where('key', 'contact')->sole()->is_visible)->toBeTrue()
        ->and($site->sections()->where('type', 'contact')->sole()->variant)->toBe('card')
        // App screenshots are the owner's to give: that part shows photos beside words instead.
        ->and($site->sections()->where('variant', 'screens')->count())->toBe(0)
        ->and($site->pages()->where('key', 'home')->sole()->sections()->get()->last()->type)->toBe('signup')
        // The AI listed three sections: the home page still has all of the design's.
        ->and($site->pages()->where('key', 'home')->sole()->sections()->get()->pluck('type')->all())
        ->toBe(['hero', 'logos', 'services', 'about', 'text', 'about', 'cta', 'cta', 'signup'])
        // The contact page opens with its form, not a second heading.
        ->and($site->pages()->where('key', 'contact')->sole()->sections()->get()->pluck('type')->all())->toBe(['contact', 'faq', 'cta'])
        // No client's logo is shown that the owner did not give.
        ->and($site->sections()->where('type', 'logos')->where('site_sections.is_visible', true)->count())->toBe(0);
});
