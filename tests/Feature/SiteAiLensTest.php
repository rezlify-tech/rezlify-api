<?php

use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** Builds a website with an AI that picks the given design and kind, and returns it with what the AI was told. */
function lnaBuild(string $description, array $brief): array
{
    Sanctum::actingAs($user = User::factory()->create());
    config(['eventai.groq_key' => 'test-key', 'pexels.key' => null, 'pixabay.key' => null]);
    $told = [];
    Http::fake(['api.groq.com/*' => function ($request) use ($brief, &$told) {
        $told[] = $request->data()['messages'][0]['content'];

        return Http::response(['choices' => [['message' => ['content' => json_encode(count($told) === 1 ? $brief : ['pages' => [['key' => 'home', 'sections' => [['ref' => 's1']]]]])]]]]);
    }]);
    $types = ['hero', 'gallery', 'pricing', 'about', 'steps', 'beforeafter', 'faq', 'booking', 'contact', 'albums', 'cta'];
    $design = ['types' => $types, 'variants' => [], 'new' => []];
    test()->postJson('/api/me/site/ai-build', ['description' => $description, 'designs' => ['lens' => $design, 'orbit' => $design]])->assertCreated();

    return [Site::query()->where('user_id', $user->id)->sole(), $told];
}

it('gives a photographer Lens, even when the AI picks another design', function () {
    [$site, $told] = lnaBuild('I am a wedding photographer in Akure and I want people to book me.', ['business_kind' => 'service', 'template_key' => 'orbit', 'mode' => 'light', 'title' => 'Kemi Ade']);

    expect($site->template_key)->toBe('lens')
        ->and($told[0])->toContain('uses the lens design')
        ->and($site->pages()->pluck('key')->all())->toContain('portfolio', 'book', 'albums');
});

it('does not give Lens to a company that only serves photographers', function () {
    [$site] = lnaBuild('An online platform that helps photography businesses send invoices.', ['business_kind' => 'company', 'template_key' => 'lens', 'mode' => 'light', 'title' => 'SnapBill']);

    expect($site->template_key)->toBe('orbit');
});
