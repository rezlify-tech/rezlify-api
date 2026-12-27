<?php

use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** A design with shop parts, lists and service times, as the website screen sends it. */
function sfaDesign(): array
{
    $types = \App\Support\SiteSectionTypes::TYPES;

    return ['types' => $types, 'variants' => array_fill_keys($types, ['default', 'two']), 'new' => [
        'menu' => ['title' => 'The menu', 'items' => [['group' => '', 'name' => 'Starter', 'text' => 'A few words', 'price' => '₦3,000', 'photo' => '']]],
        'pricing' => ['title' => 'Prices', 'items' => [['name' => 'Package', 'text' => 'What is in it', 'price' => '₦5,000']]],
        'hours' => ['title' => 'Opening hours', 'items' => [['day' => 'Monday to Friday', 'time' => '9:00 AM to 5:00 PM', 'note' => '']]],
        'services' => ['title' => 'Join us', 'items' => [['label' => 'Sunday service', 'value' => '9:00 AM · 11:00 AM']]],
        'gallery' => ['title' => 'Gallery', 'handle' => '[@yourbusiness]', 'photos' => []],
        'products' => ['title' => 'Shop', 'count' => 12],
    ]];
}

function sfaBrief(string $kind, string $type): array
{
    return ['business_kind' => $kind, 'site_type' => $type, 'template_key' => 'tech', 'mode' => 'light', 'accent' => '#0A7A55', 'title' => 'Grace Bakery'];
}

/** @return array{0: Site, 1: array, 2: \Illuminate\Testing\TestResponse} */
function sfaBuild(array $brief, array $pages, ?array $facts, ?array &$prompts = null, string $description = 'Grace Bakery bakes bread and cakes for families in town.'): array
{
    Sanctum::actingAs($user = User::factory()->create());
    Storage::fake('public');
    config(['eventai.groq_key' => 'test-key', 'pexels.key' => null, 'pixabay.key' => null]);
    $answers = [$brief, ['pages' => $pages]];
    $prompts = [];
    Http::fake(['api.groq.com/*' => function ($request) use (&$answers, &$prompts) {
        $prompts[] = $prompt = $request->data()['messages'][0]['content'];
        if ($answers !== []) {
            return Http::response(['choices' => [['message' => ['content' => json_encode(array_shift($answers))]]]]);
        }
        // The words: every box gets the same new wording.
        preg_match_all('/^\s*(f\d+) \(/m', $prompt, $f);

        return Http::response(['choices' => [['message' => ['content' => json_encode(['fields' => array_map(fn ($id) => ['id' => $id, 'text' => 'Baked with care'], $f[1])])]]]]);
    }]);

    $body = ['description' => $description, 'designs' => ['tech' => sfaDesign()]] + ($facts === null ? [] : ['facts' => $facts]);
    $response = test()->postJson('/api/me/site/ai-build', $body)->assertCreated();
    $site = Site::query()->where('user_id', $user->id)->sole();

    return [$site, $body, $response];
}

/** The sections of one kind that a visitor would see. */
function sfaShown(Site $site, string $type): \Illuminate\Support\Collection
{
    return $site->pages()->where('is_visible', true)->with('sections')->get()
        ->flatMap(fn ($page) => $page->sections->where('type', $type)->where('is_visible', true))->values();
}

function sfaPages(): array
{
    return [
        ['key' => 'home', 'sections' => [['ref' => 's1'], ['type' => 'about'], ['type' => 'services'], ['type' => 'contact']]],
        ['key' => 'menu', 'title' => 'Menu', 'sections' => [['type' => 'menu'], ['type' => 'cta']]],
        ['key' => 'shop', 'title' => 'Shop', 'sections' => [['type' => 'products'], ['type' => 'cta']]],
        ['key' => 'visit', 'title' => 'Visit', 'sections' => [['type' => 'hours'], ['type' => 'map'], ['type' => 'contact']]],
    ];
}

it('puts the owner\'s answers on the website as they typed them', function () {
    [$site, $body] = sfaBuild(sfaBrief('food', 'restaurant'), sfaPages(), [
        'whatsapp' => '0803 123 4567',
        'address' => '12 Oba Adesida Road, Akure',
        'hours' => "Monday to Saturday, 8am to 6pm\nSunday: 1pm to 5pm",
        'items' => [['name' => 'Birthday cake', 'price' => 15000], ['name' => '', 'price' => 10], ['name' => 'Meat pie', 'price' => 700]],
        'photos' => 0,
    ], $prompts);

    // The address comes from the first name of the business.
    expect($site->name)->toBe('grace');

    expect($site->contact['whatsapp'])->toBe('0803 123 4567')
        ->and($site->contact['phone'])->toBe('0803 123 4567')
        ->and($site->contact['address'])->toBe('12 Oba Adesida Road, Akure')
        ->and($site->contact['hours'])->toBe("Monday to Saturday, 8am to 6pm\nSunday: 1pm to 5pm");

    // The AI is told what they said, so the words can use it.
    expect($prompts[0])->toContain('Birthday cake ₦15,000')->toContain('8am to 6pm');

    $menu = sfaShown($site, 'menu');
    expect($menu)->toHaveCount(1)->and(array_column($menu[0]->content['items'], 'name'))->toBe(['Birthday cake', 'Meat pie'])
        ->and($menu[0]->content['items'][0]['price'])->toBe('₦15,000');

    $hours = sfaShown($site, 'hours')[0]->content['items'];
    expect($hours[0]['day'])->toBe('Monday to Saturday')->and($hours[0]['time'])->toBe('8am to 6pm')
        ->and($hours[1]['day'])->toBe('Sunday')->and($hours[1]['time'])->toBe('1pm to 5pm');

    // Food can be ordered: the priced items are in the shop, ready to buy.
    $products = $site->products()->get();
    expect($products->pluck('name')->all())->toBe(['Birthday cake', 'Meat pie'])
        ->and($products[0]->price)->toBe(1500000)
        ->and((bool) $products[0]->track_stock)->toBeFalse();
    expect(sfaShown($site, 'map'))->toHaveCount(1);
});

it('tells the screen which shop item came from which row, so photos reach it', function () {
    [, , $response] = sfaBuild(sfaBrief('shop', 'shop'), sfaPages(), ['items' => [['name' => '', 'price' => null], ['name' => 'Ankara gown', 'price' => 12000]]]);

    expect($response->json('products'))->toHaveCount(1)->and($response->json('products.0.row'))->toBe(1);
});

it('keeps the owner\'s names and prices when the words are written', function () {
    [$site, $body] = sfaBuild(sfaBrief('food', 'restaurant'), sfaPages(), ['items' => [['name' => 'Birthday cake', 'price' => 15000]], 'hours' => 'Monday to Saturday, 8am to 6pm'], $prompts);

    $this->postJson('/api/me/site/ai-finish', ['description' => $body['description'], 'step' => 'words', 'design' => ['slots' => [], 'rows' => []]], ['X-Site' => (string) $site->id])->assertOk();

    $menu = sfaShown($site, 'menu')[0]->content;
    expect($menu['items'])->toHaveCount(1)->and($menu['items'][0]['name'])->toBe('Birthday cake')->and($menu['items'][0]['price'])->toBe('₦15,000')
        ->and($menu['title'])->toBe('Baked with care');
    expect(sfaShown($site, 'hours')[0]->content['items'][0]['time'])->toBe('8am to 6pm');
});

it('leaves off a menu and times that were skipped, so nothing is made up', function () {
    [$site] = sfaBuild(sfaBrief('food', 'restaurant'), sfaPages(), []);

    expect(sfaShown($site, 'menu'))->toHaveCount(0)->and(sfaShown($site, 'hours'))->toHaveCount(0)->and(sfaShown($site, 'map'))->toHaveCount(0)
        ->and($site->products()->count())->toBe(0);
    // No made-up service times either.
    expect(sfaShown($site, 'services')->filter(fn ($s) => str_contains((string) json_encode($s->content), 'AM')))->toHaveCount(0);
    expect($site->contact['whatsapp'] ?? null)->toBeNull();
});

it('keeps what the description itself says about hours and prices', function () {
    [$site] = sfaBuild(['hours' => '9am to 6pm'] + sfaBrief('food', 'restaurant'), sfaPages(), [], $prompts, 'Grace Kitchen is open 9am to 6pm. Jollof rice is ₦2,500 a plate.');

    expect(sfaShown($site, 'menu'))->toHaveCount(1)->and(sfaShown($site, 'hours')[0]->content['items'][0])->toMatchArray(['day' => 'Open', 'time' => '9am to 6pm']);
});

it('builds as before for a screen that asks no questions', function () {
    [$site] = sfaBuild(sfaBrief('food', 'restaurant'), sfaPages(), null);

    expect(sfaShown($site, 'menu'))->toHaveCount(1);
});

it('adds a price list when the plan has none to carry the prices', function () {
    [$site] = sfaBuild(sfaBrief('service', 'service'), [
        ['key' => 'home', 'sections' => [['ref' => 's1'], ['type' => 'about'], ['type' => 'faq'], ['type' => 'cta']]],
        ['key' => 'about', 'title' => 'About', 'sections' => [['type' => 'about'], ['type' => 'steps']]],
    ], ['items' => [['name' => 'Haircut', 'price' => 3000], ['name' => 'Beard trim', 'price' => null]]]);

    $list = sfaShown($site, 'pricing');
    expect($list->count())->toBeGreaterThanOrEqual(1);
    $rows = $list->first(fn ($s) => ($s->content['items'][0]['name'] ?? '') === 'Haircut')->content['items'];
    expect($rows[0]['price'])->toBe('₦3,000')->and($rows[1]['name'])->toBe('Beard trim')->and($rows[1]['price'])->toBe('');
    expect($site->products()->count())->toBe(0);
});

it('puts the owner\'s own photos up first, and ignores addresses that are not theirs', function () {
    [$site, $body] = sfaBuild(sfaBrief('food', 'restaurant'), sfaPages(), ['photos' => 2, 'items' => [['name' => 'Meat pie', 'price' => 700]]]);
    $h = ['X-Site' => (string) $site->id];

    $url = fn () => $this->post('/api/me/site/photos', ['photo' => UploadedFile::fake()->image('a.jpg', 800, 600)], $h + ['Accept' => 'application/json'])->assertCreated()->json('data.url');
    [$one, $two, $pie] = [$url(), $url(), $url()];

    $this->postJson('/api/me/site/ai-finish', ['description' => $body['description'], 'step' => 'words', 'design' => ['slots' => ['hero' => []], 'rows' => []]], $h)->assertOk();
    $this->postJson('/api/me/site/ai-finish', [
        'description' => $body['description'], 'step' => 'pictures',
        'photos' => [$one, $two, 'https://example.com/theirs.jpg'],
        'item_photos' => [['name' => 'Meat pie', 'url' => $pie]],
    ], $h)->assertOk();

    $gallery = sfaShown($site, 'gallery');
    expect($gallery)->toHaveCount(1)->and($gallery[0]->content['photos'])->toBe([$one, $two]);
    expect(sfaShown($site, 'menu')[0]->content['items'][0]['photo'])->toBe($pie);
    expect((string) json_encode($site->sections()->get()->pluck('content')))->not->toContain('example.com')
        // The gallery's sample handle does not come with it.
        ->and((string) json_encode($gallery[0]->content))->not->toContain('yourbusiness');
});

it('refuses answers that do not make sense', function (array $facts, string $field) {
    Sanctum::actingAs(User::factory()->create());
    config(['eventai.groq_key' => 'test-key']);

    $this->postJson('/api/me/site/ai-build', ['description' => 'Grace Bakery bakes bread and cakes in town.', 'designs' => ['tech' => sfaDesign()], 'facts' => $facts])
        ->assertStatus(422)->assertJsonValidationErrors($field);
})->with([
    'a number with letters' => [['whatsapp' => 'call me'], 'facts.whatsapp'],
    'a price below one' => [['items' => [['name' => 'Bread', 'price' => 0]]], 'facts.items.0.price'],
    'too many items' => [['items' => array_fill(0, 13, ['name' => 'Bread'])], 'facts.items'],
]);
