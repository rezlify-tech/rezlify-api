<?php

use App\Enums\ShopStatus;
use App\Models\City;
use App\Models\Shop;
use App\Models\Site;
use App\Models\State;
use App\Models\User;
use App\Support\SiteContent;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(StateCitySeeder::class);
    config(['rezlify.ai.provider' => 'claude', 'rezlify.ai.anthropic_key' => 'test-key', 'rezlify.ai.site_writes_per_day' => 3]);

    $st = State::where('slug', 'lagos')->first() ?? State::first();
    $shop = new Shop([
        'name' => 'Sparkle Laundry',
        'description' => 'We wash, iron and fold. Pick-up and delivery around Ikeja. Call 08031234567.',
        'kind' => 'shop',
        'state_id' => $st->id,
        'city_id' => City::where('state_id', $st->id)->value('id'),
        'address' => '12 Allen Avenue, Ikeja',
    ]);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    $this->shop = $shop->load('user');

    $site = new Site(['draft' => SiteContent::defaults($shop)]);
    $site->shop_id = $shop->id;
    $site->name = 'sparkle';
    $site->name_held_until = now()->addHours(12);
    $site->save();

    Sanctum::actingAs($shop->user);
});

function fakeSiteWriter(array $input): void
{
    Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'tool_use', 'name' => 'write_site', 'input' => $input]]])]);
}

it('drafts the website words, cleans them and saves nothing', function () {
    fakeSiteWriter([
        'headline' => 'Fresh, folded clothes without the stress',
        'intro' => 'We pick up, wash, iron and deliver. Call 0803 123 4567 or visit www.sparkle.ng',
        'about' => "We are a laundry in Ikeja.\n\nWe have [Years in business] of experience and charge ₦2,500 per bag.",
        'badges' => ['Verified on Rezlify', 'Pick-up & delivery', '', 'Same-day ironing'],
        'offerings' => [['title' => 'Wash & fold', 'description' => 'Everyday clothes'], ['title' => '', 'description' => 'no title']],
        'steps' => [['title' => 'Book', 'text' => 'Send a request']],
        'faq' => [['q' => 'Do you pick up?', 'a' => 'Yes, around Ikeja.']],
        'cta' => ['title' => 'Ready for clean clothes?', 'text' => 'Send us a request.'],
        'seo' => ['title' => 'Sparkle Laundry, Ikeja', 'description' => 'Laundry with pick-up and delivery.'],
    ]);
    $before = Site::first()->draft;

    $res = $this->postJson('/api/me/site/write', ['answers' => ['different' => 'Same-day ironing', 'tone' => 'friendly']])->assertOk();

    $res->assertJsonPath('data.headline', 'Fresh, folded clothes without the stress')
        ->assertJsonPath('data.badges', ['Verified on Rezlify', 'Pick-up & delivery', 'Same-day ironing'])
        ->assertJsonCount(1, 'data.offerings')
        ->assertJsonPath('data.cta.title', 'Ready for clean clothes?')
        ->assertJsonPath('left', 2);
    // No phone numbers, links, prices or placeholders get through.
    expect($res->json('data.intro'))->not->toContain('0803')->not->toContain('www.')
        ->and($res->json('data.about'))->not->toContain('[')->not->toContain('2,500');
    expect(Site::first()->draft)->toEqual($before);

    // The address and the phone number in the description never go to the AI.
    Http::assertSent(function ($req) {
        $prompt = $req['messages'][0]['content'][0]['text'];

        return ! str_contains($prompt, 'Allen Avenue') && str_contains($prompt, 'Sparkle Laundry')
            && str_contains($prompt, 'Only these parts: headline, intro, about');
    });
});

it('writes just the parts asked for', function () {
    fakeSiteWriter(['faq' => [['q' => 'How long does it take?', 'a' => 'Usually two days.']], 'headline' => 'ignored']);

    $this->postJson('/api/me/site/write', ['parts' => ['faq']])->assertOk()
        ->assertJsonMissingPath('data.headline')
        ->assertJsonPath('data.faq.0.q', 'How long does it take?');

    Http::assertSent(fn ($req) => array_keys($req['tools'][0]['input_schema']['properties']) === ['faq']);
});

it('writes the text for each service page, for the services they have', function () {
    fakeSiteWriter(['details' => [
        ['title' => 'Wash & fold', 'text' => 'Everyday clothes washed, dried and folded. Call 08031234567.'],
        ['title' => 'Ironing', 'text' => ''],
    ]]);

    $this->postJson('/api/me/site/write', ['parts' => ['details'], 'services' => ['Wash & fold', 'Ironing']])->assertOk()
        ->assertJsonCount(1, 'data.details')
        ->assertJsonPath('data.details.0.title', 'Wash & fold')
        ->assertJsonPath('data.details.0.text', 'Everyday clothes washed, dried and folded. Call.');

    Http::assertSent(fn ($req) => str_contains($req['messages'][0]['content'][0]['text'], 'with the same title: Wash & fold; Ironing'));
});

it('skips service pages when there are no services yet', function () {
    Http::fake();
    $this->postJson('/api/me/site/write', ['parts' => ['details']])->assertStatus(422);
    Http::assertNothingSent();
});

it('has a daily limit, and is off when AI is off', function () {
    fakeSiteWriter(['headline' => 'Clean clothes, every time']);
    foreach (range(1, 3) as $i) {
        $this->postJson('/api/me/site/write', ['parts' => ['headline']])->assertOk();
    }
    $this->postJson('/api/me/site/write', ['parts' => ['headline']])->assertStatus(429);

    config(['rezlify.ai.anthropic_key' => null]);
    $this->postJson('/api/me/site/write')->assertStatus(503);
    $this->getJson('/api/me/site')->assertJsonPath('options.aiWrite', false);
});

it('says so when nothing usable comes back', function () {
    fakeSiteWriter(['headline' => '   ']);
    $this->postJson('/api/me/site/write', ['parts' => ['headline']])->assertStatus(422);
});

it('rejects unknown parts and tones', function () {
    $this->postJson('/api/me/site/write', ['parts' => ['prices'], 'answers' => ['tone' => 'angry']])
        ->assertStatus(422)->assertJsonValidationErrors(['parts.0', 'answers.tone']);
});

it('rewrites one piece of text, cleaned and within its limit', function () {
    Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'tool_use', 'name' => 'rewrite_text', 'input' => ['text' => '"We go wash, iron and fold your clothes sharp sharp. Call 0803 123 4567"']]]])]);

    $res = $this->postJson('/api/me/site/rewrite', ['text' => 'We wash, iron and fold.', 'how' => 'pidgin', 'max' => 60, 'where' => 'texts:hero/intro'])->assertOk();

    expect($res->json('data.text'))->not->toContain('0803')->not->toStartWith('"')
        ->and(mb_strlen($res->json('data.text')))->toBeLessThanOrEqual(60);
    Http::assertSent(fn ($req) => str_contains($req['messages'][0]['content'][0]['text'], 'Nigerian Pidgin'));
});

it('says so when the rewrite is the same words', function () {
    Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'tool_use', 'name' => 'rewrite_text', 'input' => ['text' => 'We wash, iron and fold.']]]])]);
    $this->postJson('/api/me/site/rewrite', ['text' => 'We wash, iron and fold.', 'how' => 'rewrite', 'max' => 200])->assertStatus(422);
});

it('checks what it is asked to do', function () {
    $this->postJson('/api/me/site/rewrite', ['text' => '', 'how' => 'shout', 'max' => 5])
        ->assertStatus(422)->assertJsonValidationErrors(['text', 'how', 'max']);
});
