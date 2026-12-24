<?php

use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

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
        ->and($site->pages()->where('show_in_menu', true)->orderBy('position')->pluck('key')->all())->toBe(['home', 'what-we-do', 'how-we-work'])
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
