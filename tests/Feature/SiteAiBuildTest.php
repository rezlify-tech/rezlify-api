<?php

use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function sabFake(array $brief, array $layout): void
{
    config(['eventai.groq_key' => 'test-key', 'pexels.key' => null]);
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
        ['template_key' => 'studio', 'mode' => 'light', 'accent' => '#FFEE00', 'title' => 'Ada Hair', 'phone' => '0803 123 4567', 'email' => 'made@up.com'],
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
        ->and($site->colors['accent'])->not->toBe('#FFEE00');

    $home = $site->pages()->where('key', 'home')->sole()->sections()->orderBy('position')->get();
    expect($home->pluck('type')->all())->toBe(['hero', 'pricing', 'reviews', 'booking'])
        ->and($home[0]->variant)->toBe('centered')
        ->and($home[3]->variant)->toBe('form')
        ->and((bool) $home[2]->is_visible)->toBeFalse();

    $menu = $site->pages()->where('show_in_menu', true)->orderBy('position')->pluck('key')->all();
    expect($menu)->toBe(['home', 'prices']);
});

it('asks for more words, and makes nothing', function () {
    Sanctum::actingAs(User::factory()->create());
    sabFake([], []);

    $this->postJson('/api/me/site/ai-build', ['description' => 'a website', 'designs' => sabDesigns()])->assertStatus(422);
    expect(Site::query()->count())->toBe(0);
});
