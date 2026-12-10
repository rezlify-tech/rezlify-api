<?php

use App\Enums\ShopStatus;
use App\Models\City;
use App\Models\Shop;
use App\Models\SiteSection;
use App\Models\State;
use App\Models\User;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

const DESCRIPTION = 'We sell fresh vegetables and groceries in Akure. Free delivery over 20,000 naira.';

beforeEach(function () {
    config(['rezlify.ai.provider' => 'gemini', 'rezlify.ai.gemini_key' => 'g-key']);
    $this->seed(StateCitySeeder::class);
    $state = State::first();
    $shop = new Shop(['name' => 'Bola Fresh', 'description' => 'Groceries.', 'kind' => 'shop', 'state_id' => $state->id, 'city_id' => City::where('state_id', $state->id)->value('id'), 'address' => '1 Market Road']);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    $this->owner = $shop->user->fresh();
    Sanctum::actingAs($this->owner);
    $this->postJson('/api/me/site', ['template_key' => 'studio', 'mode' => 'light', 'title' => 'Bola Fresh Market', 'name' => 'bolafresh'])->assertCreated();
});

/** The AI answers every box it is asked about with "Fresh words for fN", except what $override says. */
function aiWrites(array $override = []): void
{
    $GLOBALS['ai_override'] = $override;
    Http::fake(['generativelanguage.googleapis.com/*' => function ($request) {
        $prompt = $request['contents'][0]['parts'][0]['text'];
        preg_match_all('/^\s*(f\d+) \(/m', $prompt, $ids);
        $fields = array_map(fn ($id) => ['id' => $id, 'text' => $GLOBALS['ai_override'][$id] ?? "Fresh words for {$id}"], $ids[1]);

        return Http::response(['candidates' => [['content' => ['parts' => [['functionCall' => ['name' => 'write_site', 'args' => ['fields' => $fields]]]]]]]]);
    }]);
}

/** Sections still holding [bracketed] starter words in their text, not counting reviews (AI never writes those). */
function bracketed(): int
{
    return SiteSection::where('type', '!=', 'reviews')->get()->filter(function ($section) {
        $found = false;
        $content = $section->content;
        array_walk_recursive($content, function ($value) use (&$found) {
            $found = $found || (is_string($value) && preg_match('/\[[^\]]+\]/', $value) === 1);
        });

        return $found;
    })->count();
}

it('replaces the starter words with the AI\'s and leaves nothing in brackets that it could write', function () {
    aiWrites();
    expect(bracketed())->toBeGreaterThan(0);

    $result = $this->postJson('/api/me/site/ai-fill', ['description' => DESCRIPTION])->assertOk()->json();

    expect($result['filled'])->toBeGreaterThan(10)
        ->and($result['remaining'])->toBe(0)
        ->and($result['message'])->toContain('Done');
    expect(bracketed())->toBe(5); // a stat value and four price names: the AI never writes names or numbers

    $hero = SiteSection::where('type', 'hero')->first();
    expect($hero->content['intro'])->toStartWith('Fresh words for f')
        ->and($hero->content['headline'])->toBe('Quality service you can trust.'); // not a placeholder: untouched

    // The same starter words that were repeated on several pages are all filled.
    expect(SiteSection::where('type', 'steps')->get()->every(fn ($s) => str_starts_with($s->content['items'][2]['text'], 'Fresh words')))->toBeTrue();
});

it('never writes reviews, and keeps blank, bracketed or made-up answers out', function () {
    aiWrites(['f1' => '', 'f2' => 'Visit https://scam.example now', 'f3' => 'Only ₦500 each', 'f4' => 'Still [bracketed]', 'f5' => 'Call us on 0803 123 4567']);

    $this->postJson('/api/me/site/ai-fill', ['description' => DESCRIPTION])->assertOk();

    $review = SiteSection::where('type', 'reviews')->first();
    expect($review->content['items'][0]['text'])->toStartWith('['); // reviews are never AI-written

    // The boxes it got wrong were refused, so they still wait for the owner.
    $hero = SiteSection::where('type', 'hero')->first();
    expect($hero->content['eyebrow'])->toStartWith('[')->and($hero->content['intro'])->toStartWith('[');
    $all = json_encode(SiteSection::all()->map->content);
    expect($all)->not->toContain('scam.example')->and($all)->not->toContain('₦500')->and($all)->not->toContain('0803 123 4567');
});

it('keeps the owner\'s own words, and only fills what is still a placeholder', function () {
    aiWrites();
    $intro = SiteSection::where('type', 'hero')->first();
    $intro->update(['content' => ['intro' => 'My own welcome words.'] + $intro->content]);

    $this->postJson('/api/me/site/ai-fill', ['description' => DESCRIPTION])->assertOk();

    expect($intro->fresh()->content['intro'])->toBe('My own welcome words.');
});

it('can fill just one part', function () {
    aiWrites();
    $story = SiteSection::where('type', 'about')->where('variant', 'split')->first();

    $result = $this->postJson('/api/me/site/ai-fill', ['description' => DESCRIPTION, 'section_id' => $story->id])->assertOk()->json();

    expect($result['filled'])->toBeGreaterThan(0)->and($story->fresh()->content['text'])->toStartWith('Fresh words')
        ->and(SiteSection::where('type', 'hero')->first()->content['intro'])->toStartWith('[');
});

it('needs a real description, a website, and AI switched on', function () {
    aiWrites();
    $this->postJson('/api/me/site/ai-fill', ['description' => 'shop'])->assertJsonValidationErrors('description');

    config(['rezlify.ai.gemini_key' => null, 'rezlify.ai.anthropic_key' => null, 'rezlify.ai.openai_key' => null]);
    $this->postJson('/api/me/site/ai-fill', ['description' => DESCRIPTION])->assertStatus(503);
    $this->getJson('/api/features')->assertJsonPath('siteFill', false);
});

it('limits how many times an owner can run it in a day, and does not charge for a site with nothing left to write', function () {
    aiWrites();
    config(['rezlify.ai.site_fills_per_day' => 1]);
    RateLimiter::clear('site-fill:'.$this->owner->id);

    $this->postJson('/api/me/site/ai-fill', ['description' => DESCRIPTION])->assertOk();
    // Everything has been written, so this is free and does not hit the limit.
    $this->postJson('/api/me/site/ai-fill', ['description' => DESCRIPTION])->assertOk()->assertJsonPath('filled', 0);

    // A new placeholder appears; now the limit applies.
    $section = SiteSection::where('type', 'hero')->first();
    $section->update(['content' => ['text' => '[Something to fill]'] + $section->content]);
    $this->postJson('/api/me/site/ai-fill', ['description' => DESCRIPTION])->assertStatus(429);
});

it('says so when the AI is down, and keeps the website as it was', function () {
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response('down', 500)]);
    $before = bracketed();

    $this->postJson('/api/me/site/ai-fill', ['description' => DESCRIPTION])->assertStatus(503);

    expect(bracketed())->toBe($before);
});
