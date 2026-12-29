<?php

use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** Builds a website with an AI that picks the given design and kind, and returns it with what the AI was told. */
function hvnBuild(string $description, array $brief): array
{
    Sanctum::actingAs($user = User::factory()->create());
    config(['eventai.groq_key' => 'test-key', 'pexels.key' => null, 'pixabay.key' => null]);
    $told = [];
    Http::fake(['api.groq.com/*' => function ($request) use ($brief, &$told) {
        $told[] = $request->data()['messages'][0]['content'];

        return Http::response(['choices' => [['message' => ['content' => json_encode(count($told) === 1 ? $brief : ['pages' => [['key' => 'home', 'sections' => [['ref' => 's1'], ['ref' => 's2']]]]])]]]]);
    }]);
    $types = ['hero', 'listings', 'booking', 'services', 'about', 'cta', 'steps', 'faq', 'contact'];
    $design = ['types' => $types, 'variants' => [], 'new' => []];
    test()->postJson('/api/me/site/ai-build', ['description' => $description, 'designs' => ['dwell' => $design, 'orbit' => $design]])->assertCreated();

    return [Site::query()->where('user_id', $user->id)->sole(), $told];
}

it('gives a house agent Haven, even when the AI picks another design', function () {
    [$site, $told] = hvnBuild('I am a house agent in Akure and I want people to book viewings.', ['business_kind' => 'service', 'template_key' => 'orbit', 'mode' => 'light', 'title' => 'Femi Homes']);

    expect($site->template_key)->toBe('dwell')
        ->and($told[0])->toContain('uses the dwell design')
        ->and($site->pages()->pluck('key')->all())->toContain('homes', 'book', 'landlords');
});

it('does not give Haven to software made for agents', function () {
    [$site] = hvnBuild('A software platform that helps estate agents send invoices.', ['business_kind' => 'company', 'template_key' => 'dwell', 'mode' => 'light', 'title' => 'RentBill']);

    expect($site->template_key)->toBe('orbit');
});
