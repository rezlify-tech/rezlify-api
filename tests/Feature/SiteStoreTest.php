<?php

use App\Enums\ListingStatus;
use App\Enums\ShopStatus;
use App\Enums\UserRole;
use App\Models\City;
use App\Models\Conversation;
use App\Models\Listing;
use App\Models\Shop;
use App\Models\Site;
use App\Models\SiteRequest;
use App\Models\State;
use App\Models\User;
use App\Notifications\RezlifyEmail;
use App\Support\AppSettings;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DemoListingSeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([StateCitySeeder::class, CategorySeeder::class, DemoListingSeeder::class]);
    Notification::fake();
    config(['rezlify.admin_emails' => ['myrezlify@gmail.com'], 'rezlify.sites_domain' => 'rezlify.com']);

    $st = State::where('slug', 'lagos')->first() ?? State::first();
    $shop = new Shop([
        'name' => 'Tunde Gadgets',
        'description' => 'Phones, laptops and accessories.',
        'kind' => 'shop',
        'state_id' => $st->id,
        'city_id' => City::where('state_id', $st->id)->value('id'),
        'address' => '3 Computer Village, Ikeja',
    ]);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    $this->storeShop = $shop->load('user');
    $this->storeOwner = $shop->user->fresh();

    // Give the shop six of the demo products, oldest first.
    $this->items = Listing::where('status', ListingStatus::Active)->orderBy('id')->take(6)->get();
    foreach ($this->items->values() as $i => $listing) {
        $listing->forceFill(['shop_id' => $shop->id, 'user_id' => $shop->user_id, 'published_at' => now()->subDays(10 - $i), 'views_count' => $i, 'boosted_until' => null, 'best_before' => null])->save();
    }
});

function storeSite(): Site
{
    Sanctum::actingAs(test()->storeOwner);
    test()->postJson('/api/me/site', ['name' => 'tundegadgets'])->assertCreated();

    return Site::first();
}

it('picks the type from what the business does, and the owner can change it', function () {
    storeSite();
    $res = $this->getJson('/api/me/site')->assertOk()
        ->assertJsonPath('data.draft.type', 'store')
        ->assertJsonPath('data.draft.theme.grid', true)
        ->assertJsonPath('data.draft.theme.strip', true)
        ->assertJsonPath('data.options.autoType', 'store');
    $keys = collect($res->json('data.draft.sections'));
    expect($keys->pluck('key')->take(7)->all())->toBe(['categories', 'featured', 'new', 'hot', 'deals', 'buynow', 'popular'])
        ->and($keys->firstWhere('key', 'deals')['on'])->toBeFalse()
        ->and($res->json('data.options.listings'))->toHaveCount(6);

    // Switching off FAQ, then trying the business layout: FAQ stays off, the shelves go.
    $sections = $keys->map(fn ($s) => $s['key'] === 'faq' ? ['key' => 'faq', 'on' => false] : $s)->all();
    $this->putJson('/api/me/site', ['sections' => $sections])->assertOk();
    $draft = $this->putJson('/api/me/site', ['type' => 'business', 'theme' => ['grid' => false, 'strip' => false]])->assertOk()->json('data.draft');
    $keys = collect($draft['sections']);
    expect($draft['type'])->toBe('business')
        ->and($draft['theme']['grid'])->toBeFalse()
        ->and($draft['theme']['strip'])->toBeFalse()
        ->and($keys->pluck('key'))->not->toContain('new')->toContain('products')
        ->and($keys->firstWhere('key', 'faq')['on'])->toBeFalse();

    $this->putJson('/api/me/site', ['type' => 'shop'])->assertJsonValidationErrors('type');
});

it('features only the owner\'s products on sale, up to 8, and sets the Under ₦X shelf', function () {
    storeSite();
    $ids = $this->items->take(2)->pluck('id')->reverse()->values()->all();
    $this->putJson('/api/me/site', ['featured' => $ids, 'dealsUnder' => 50000])->assertOk()
        ->assertJsonPath('data.draft.featured', $ids)
        ->assertJsonPath('data.draft.dealsUnder', 50000);

    // One of the products now belongs to another seller.
    $someoneElses = $this->items->last()->id;
    Listing::whereKey($someoneElses)->update(['shop_id' => null, 'user_id' => User::factory()->create()->id]);
    $this->putJson('/api/me/site', ['featured' => [$someoneElses]])->assertJsonValidationErrors('featured');
    $this->putJson('/api/me/site', ['featured' => array_fill(0, 9, $ids[0])])->assertJsonValidationErrors('featured');
    $this->putJson('/api/me/site', ['dealsUnder' => 100])->assertJsonValidationErrors('dealsUnder');
});

it('fills the store shelves and the products page from the business\'s live products', function () {
    $site = storeSite();
    $sections = collect($this->getJson('/api/me/site')->json('data.draft.sections'))
        ->map(fn ($s) => $s['key'] === 'deals' ? ['key' => 'deals', 'on' => true] : $s)->all();
    $cheapest = $this->items->sortBy('price')->first();
    $featured = [$this->items[3]->id, $this->items[1]->id];
    $this->putJson('/api/me/site', ['sections' => $sections, 'featured' => $featured, 'dealsUnder' => max(500, (int) ceil($cheapest->price / 100))])->assertOk();

    // A buyer asked about one product this week.
    $buyer = User::factory()->create();
    $chatted = $this->items[0];
    $conversation = new Conversation();
    $conversation->forceFill(['listing_id' => $chatted->id, 'buyer_id' => $buyer->id, 'seller_id' => $this->storeOwner->id])->save();

    // The owner sees the draft's shelves.
    $res = $this->getJson('/api/sites/tundegadgets/store')->assertOk();
    expect(collect($res->json('shelves.new'))->pluck('id')->first())->toBe($this->items->last()->id)
        ->and(collect($res->json('shelves.featured'))->pluck('id')->all())->toBe($featured)
        ->and(collect($res->json('shelves.hot'))->pluck('id')->all())->toBe([$chatted->id])
        ->and(collect($res->json('shelves.popular'))->pluck('id')->first())->toBe($this->items->last()->id)
        ->and(collect($res->json('shelves.deals'))->pluck('id'))->toContain($cheapest->id)
        ->and($res->json('total'))->toBe(6)
        ->and(array_sum(array_column($res->json('categories'), 'count')))->toBe(6);

    $page = $this->getJson('/api/sites/tundegadgets/products?sort=price_asc')->assertOk();
    expect($page->json('data'))->toHaveCount(6)
        ->and($page->json('data.0.id'))->toBe($cheapest->id)
        ->and($page->json('meta.total'))->toBe(6);
    $slug = $res->json('categories.0.slug');
    expect(collect($this->getJson("/api/sites/tundegadgets/products?category={$slug}")->json('data'))->count())->toBe($res->json('categories.0.count'));
    $this->getJson('/api/sites/tundegadgets/products?sort=random')->assertJsonValidationErrors('sort');

    // Not live yet: nobody else can see it, except with a preview link.
    $this->app['auth']->forgetGuards();
    $this->getJson('/api/sites/tundegadgets/store')->assertNotFound();
    $this->getJson('/api/sites/tundegadgets/products')->assertNotFound();
    Sanctum::actingAs($this->storeOwner);
    $token = str($this->postJson('/api/me/site/preview-link')->json('url'))->after('preview=')->toString();
    $this->app['auth']->forgetGuards();
    $this->getJson("/api/sites/tundegadgets/store?preview={$token}")->assertOk();
    $this->getJson('/api/sites/nobody/store')->assertNotFound();
});

it('costs ₦9,800 for 6 months unless staff change it', function () {
    expect((int) AppSettings::get('site_fee_naira'))->toBe(9800)
        ->and((int) AppSettings::get('site_period_months'))->toBe(6);
});

it('takes a custom website request, tells our team and the customer, and staff follow it up', function () {
    $this->getJson('/api/site-requests/options')->assertOk()->assertJsonPath('needs.0.key', 'store');

    $this->postJson('/api/site-requests', ['name' => 'Bisi', 'email' => 'bisi@example.com', 'needs' => [], 'budget' => 'unsure', 'timeline' => 'flexible', 'contact_by' => 'email'])
        ->assertJsonValidationErrors('needs');
    $this->postJson('/api/site-requests', ['name' => 'Bisi', 'email' => 'bisi@example.com', 'needs' => ['store'], 'budget' => 'unsure', 'timeline' => 'flexible', 'contact_by' => 'whatsapp'])
        ->assertJsonValidationErrors('phone');

    Sanctum::actingAs($this->storeOwner);
    $res = $this->postJson('/api/site-requests', [
        'name' => 'Bisi Ade', 'email' => 'Bisi@Example.com', 'phone' => '+234 803 123 4567', 'business_name' => 'Bisi Bakes',
        'needs' => ['store', 'booking', 'store'], 'budget' => '300k_700k', 'timeline' => '1_month',
        'details' => 'Cake orders with delivery dates.', 'contact_by' => 'whatsapp',
    ])->assertCreated()->assertJsonPath('data.reference', 'RZC-000001');

    $request = SiteRequest::first();
    expect($request->email)->toBe('bisi@example.com')
        ->and($request->phone)->toBe('08031234567')
        ->and($request->needs)->toBe(['store', 'booking'])
        ->and($request->shop_id)->toBe($this->storeShop->id)
        ->and($request->status)->toBe('new');

    Notification::assertSentOnDemand(RezlifyEmail::class, fn ($n, $channels, $notifiable) => $n->kind === 'site_request_admin' && $notifiable->routes['mail'] === 'myrezlify@gmail.com');
    Notification::assertSentOnDemand(RezlifyEmail::class, fn ($n, $channels, $notifiable) => $n->kind === 'site_request_received' && $notifiable->routes['mail'] === 'bisi@example.com');

    // Only staff who review businesses (staff pages don't exist for everyone else).
    $this->getJson('/api/admin/site-requests')->assertNotFound();
    $moderator = User::factory()->create();
    $moderator->forceFill(['role' => UserRole::Moderator])->save();
    Sanctum::actingAs($moderator->fresh());

    $this->getJson('/api/admin/site-requests')->assertOk()
        ->assertJsonPath('data.0.reference', 'RZC-000001')
        ->assertJsonPath('data.0.staff.shop.name', 'Tunde Gadgets')
        ->assertJsonPath('counts.new', 1);
    $this->patchJson("/api/admin/site-requests/{$request->id}", ['status' => 'quoted', 'notes' => 'Sent a quote for ₦450,000.'])->assertOk()
        ->assertJsonPath('data.status', 'quoted')
        ->assertJsonPath('data.staff.notes', 'Sent a quote for ₦450,000.');
    $this->patchJson("/api/admin/site-requests/{$request->id}", ['status' => 'maybe'])->assertJsonValidationErrors('status');
    $this->getJson('/api/admin/site-requests?status=won')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/admin/site-requests?q=bakes')->assertOk()->assertJsonCount(1, 'data');
});

it('keeps a store\'s look, announcement, banners and policies, with starter policy text', function () {
    $site = storeSite();
    $res = $this->getJson('/api/me/site')->assertOk()
        ->assertJsonPath('data.draft.store.look', 'minimal')
        ->assertJsonPath('data.draft.store.announcement', null)
        ->assertJsonPath('data.options.storeLooks', ['boutique', 'mega', 'minimal']);
    expect($res->json('data.draft.store.policyText.returns'))->toContain('Rezlify holds the money')
        ->and($res->json('data.options.categories'))->not->toBeEmpty();

    $category = $res->json('data.options.categories.0.slug');
    $product = $this->items->first()->id;
    $this->putJson('/api/me/site', ['store' => [
        'look' => 'boutique',
        'announcement' => ['text' => 'Free delivery in Ibadan this week', 'link' => 'products'],
        'banners' => [
            ['photo' => "sites/{$site->id}/banner.jpg", 'title' => 'New in', 'text' => 'Fresh stock every Friday', 'button' => 'Shop now', 'link' => "category:{$category}"],
            ['photo' => "sites/{$site->id}/b2.jpg", 'link' => "product:{$product}"],
        ],
        'policies' => ['shipping' => 'We deliver across Oyo State within 2 days.'],
    ]])->assertOk()
        ->assertJsonPath('data.draft.store.look', 'boutique')
        ->assertJsonPath('data.draft.store.announcement.text', 'Free delivery in Ibadan this week')
        ->assertJsonPath('data.draft.store.banners.0.link', "category:{$category}")
        ->assertJsonPath('data.draft.store.policyText.shipping', 'We deliver across Oyo State within 2 days.')
        ->assertJsonPath('data.draft.store.policies.returns', null);

    $this->putJson('/api/me/site', ['store' => ['banners' => [['photo' => 'sites/someone-else/x.jpg']]]])->assertJsonValidationErrors('store.banners.0.photo');
    $this->putJson('/api/me/site', ['store' => ['banners' => [['photo' => "sites/{$site->id}/x.jpg", 'link' => 'category:not-sold-here']]]])->assertJsonValidationErrors('store.banners.0.link');
    $this->putJson('/api/me/site', ['store' => ['look' => 'neon']])->assertJsonValidationErrors('store.look');
});

it('shows one product of the store with more from the same store, and only the store\'s own', function () {
    storeSite();
    $product = $this->items->first();
    $res = $this->getJson("/api/sites/tundegadgets/products/{$product->id}")->assertOk()
        ->assertJsonPath('data.id', $product->id)
        ->assertJsonPath('soldOut', false);
    expect($res->json('data.photos'))->toBeArray()
        ->and(collect($res->json('related'))->pluck('id'))->not->toContain($product->id)
        ->and($res->json('related'))->toHaveCount(5);

    $someoneElses = Listing::where('status', ListingStatus::Active)->whereNotIn('id', $this->items->pluck('id'))->value('id');
    if ($someoneElses) {
        $this->getJson("/api/sites/tundegadgets/products/{$someoneElses}")->assertNotFound();
    }
});

it('lets a signed-in buyer see and track their orders from this store only', function () {
    storeSite();
    // Not live: let the buyer see the page through a preview link.
    $token = str($this->postJson('/api/me/site/preview-link')->json('url'))->after('preview=')->toString();

    $buyer = User::factory()->create();
    $order = new \App\Models\Order(['listing_id' => $this->items->first()->id, 'buyer_id' => $buyer->id, 'seller_id' => $this->storeOwner->id, 'quantity' => 1, 'delivery_method' => 'meetup', 'item_amount' => 100000, 'fee_amount' => 0, 'seller_amount' => 100000]);
    $order->save();

    $this->app['auth']->forgetGuards();
    $this->getJson("/api/sites/tundegadgets/orders?preview={$token}")->assertUnauthorized();

    Sanctum::actingAs($buyer);
    $this->getJson("/api/sites/tundegadgets/orders?preview={$token}")->assertOk()->assertJsonPath('data.0.reference', $order->reference);
    $this->getJson("/api/sites/tundegadgets/orders/".strtolower($order->reference)."?preview={$token}")->assertOk()->assertJsonPath('data.id', $order->id);
    $this->getJson("/api/sites/tundegadgets/orders/RZ-NOPE00?preview={$token}")->assertNotFound();
});

it('lets a store make its own sections: a name, products and a style, placed with the others', function () {
    $site = storeSite();
    $ids = $this->items->take(3)->pluck('id')->reverse()->values()->all();

    $draft = $this->putJson('/api/me/site', ['collections' => [
        ['title' => 'Owambe Collection', 'text' => 'For every party', 'style' => 'banner', 'photo' => "sites/{$site->id}/owambe.jpg", 'button' => 'Shop it', 'products' => $ids],
        ['title' => 'Under the radar', 'style' => 'carousel', 'products' => [$ids[0]]],
    ]])->assertOk()->json('data.draft');

    $id = $draft['collections'][0]['id'];
    expect($id)->toMatch('/^[a-z0-9]{8}$/')
        ->and($draft['collections'][0]['products'])->toBe($ids)
        ->and($draft['collections'][1]['style'])->toBe('carousel');
    $keys = collect($draft['sections'])->pluck('key');
    // After the shelves, before About.
    expect($keys->search("col:{$id}"))->toBeGreaterThan($keys->search('popular'))
        ->and($keys->search("col:{$id}"))->toBeLessThan($keys->search('about'))
        ->and(collect($draft['sections'])->firstWhere('key', "col:{$id}")['on'])->toBeTrue();

    // The store shows its products, in the order chosen.
    $feed = $this->getJson('/api/sites/tundegadgets/store')->assertOk();
    expect(collect($feed->json("collections.{$id}"))->pluck('id')->all())->toBe($ids);

    // Renamed and moved to the top; keeps its id.
    $sections = collect($draft['sections'])->reject(fn ($s) => $s['key'] === "col:{$id}")->prepend(['key' => "col:{$id}", 'on' => true])->values()->all();
    $this->putJson('/api/me/site', ['sections' => $sections])->assertOk()->assertJsonPath('data.draft.sections.0.key', "col:{$id}");
    $this->putJson('/api/me/site', ['collections' => [['id' => $id, 'title' => 'Owambe 2026', 'style' => 'grid', 'products' => $ids]]])->assertOk()
        ->assertJsonPath('data.draft.collections.0.id', $id)
        ->assertJsonPath('data.draft.collections.0.title', 'Owambe 2026')
        ->assertJsonPath('data.draft.sections.0.key', "col:{$id}");

    // Deleting it takes it off the page.
    $keys = collect($this->putJson('/api/me/site', ['collections' => []])->assertOk()->json('data.draft.sections'))->pluck('key');
    expect($keys->filter(fn ($k) => str_starts_with($k, 'col:')))->toBeEmpty();
});

it('only takes the store\'s own products and uploads in its sections, and up to the limits', function () {
    $site = storeSite();
    $someoneElses = Listing::where('status', ListingStatus::Active)->whereNotIn('id', $this->items->pluck('id'))->value('id') ?? str_repeat('Z', 26);
    $this->putJson('/api/me/site', ['collections' => [['title' => 'Mixed', 'style' => 'grid', 'products' => [$someoneElses]]]])->assertJsonValidationErrors('collections.0.products');
    $this->putJson('/api/me/site', ['collections' => [['title' => 'Photo', 'style' => 'banner', 'photo' => 'sites/elsewhere/x.jpg', 'products' => []]]])->assertJsonValidationErrors('collections.0.photo');
    $this->putJson('/api/me/site', ['collections' => [['title' => 'Odd', 'style' => 'slideshow', 'products' => []]]])->assertJsonValidationErrors('collections.0.style');
    $this->putJson('/api/me/site', ['collections' => array_fill(0, 7, ['title' => 'Too many', 'style' => 'grid', 'products' => []])])->assertJsonValidationErrors('collections');
    $this->putJson('/api/me/site', ['sections' => [['key' => 'col:x', 'on' => true]]])->assertJsonValidationErrors('sections.0.key');
});

it('keeps the page\'s own logo and tab icon, uploaded for this page only', function () {
    $site = storeSite();
    $this->getJson('/api/me/site')->assertOk()
        ->assertJsonPath('data.draft.brand.logoType', 'shop')
        ->assertJsonPath('data.draft.brand.iconType', 'auto')
        ->assertJsonPath('data.draft.brand.showName', true);

    $res = $this->putJson('/api/me/site', ['brand' => ['logoType' => 'upload', 'logo' => "sites/{$site->id}/logo.webp", 'iconType' => 'upload', 'favicon' => "sites/{$site->id}/icon.webp", 'showName' => false]])
        ->assertOk()
        ->assertJsonPath('data.draft.brand.logo', "sites/{$site->id}/logo.webp")
        ->assertJsonPath('data.draft.brand.showName', false);
    expect($res->json('data.draft.brand.logoUrl'))->toContain('logo.webp')
        ->and($res->json('data.draft.brand.faviconUrl'))->toContain('icon.webp');

    // Taking the picture away needs another kind of logo.
    $this->putJson('/api/me/site', ['brand' => ['logo' => null]])->assertJsonValidationErrors('brand.logo');
    $this->putJson('/api/me/site', ['brand' => ['logo' => null, 'logoType' => 'shop']])->assertOk()
        ->assertJsonPath('data.draft.brand.logo', null)
        ->assertJsonPath('data.draft.brand.favicon', "sites/{$site->id}/icon.webp");
    $this->putJson('/api/me/site', ['brand' => ['favicon' => 'sites/someone-else/icon.webp']])->assertJsonValidationErrors('brand.favicon');
    $this->putJson('/api/me/site', ['brand' => ['logoType' => 'upload']])->assertJsonValidationErrors('brand.logo');
});

it('makes a logo from letters or an icon, on a colour and in a shape, and can rename the top of the page', function () {
    storeSite();
    // Starts from the business's initials.
    $res = $this->getJson('/api/me/site')->assertOk()->assertJsonPath('data.draft.brand.mark.kind', 'text');
    expect($res->json('data.draft.brand.mark.text'))->toMatch('/^[\p{Lu}\p{Lo}\p{N}]{1,2}$/u')
        ->and($res->json('data.draft.brand.mark.text'))->toStartWith(mb_strtoupper(mb_substr(trim(test()->storeShop->name), 0, 1)));

    $this->putJson('/api/me/site', ['brand' => [
        'logoType' => 'mark',
        'iconType' => 'auto',
        'name' => '  Rez Gadgets  ',
        'mark' => ['kind' => 'icon', 'icon' => 'smartphone', 'bg' => 'gradient', 'color' => '#f68b1e', 'color2' => '#c2410c', 'shape' => 'squircle', 'scale' => 70, 'font' => 'serif'],
    ]])->assertOk()
        ->assertJsonPath('data.draft.brand.logoType', 'mark')
        ->assertJsonPath('data.draft.brand.name', 'Rez Gadgets')
        ->assertJsonPath('data.draft.brand.mark.icon', 'smartphone')
        ->assertJsonPath('data.draft.brand.mark.color', '#F68B1E')
        ->assertJsonPath('data.draft.brand.mark.shape', 'squircle')
        ->assertJsonPath('data.draft.brand.mark.scale', 70);

    $this->putJson('/api/me/site', ['brand' => ['mark' => ['kind' => 'text', 'text' => 'RG']]])->assertOk()
        ->assertJsonPath('data.draft.brand.mark.text', 'RG')
        ->assertJsonPath('data.draft.brand.mark.icon', 'smartphone');
    $this->putJson('/api/me/site', ['brand' => ['name' => '']])->assertOk()->assertJsonPath('data.draft.brand.name', null);

    $this->putJson('/api/me/site', ['brand' => ['mark' => ['icon' => 'skull-and-bones']]])->assertJsonValidationErrors('brand.mark.icon');
    $this->putJson('/api/me/site', ['brand' => ['mark' => ['text' => 'ABCD']]])->assertJsonValidationErrors('brand.mark.text');
    $this->putJson('/api/me/site', ['brand' => ['mark' => ['text' => '<b>']]])->assertJsonValidationErrors('brand.mark.text');
    $this->putJson('/api/me/site', ['brand' => ['mark' => ['color' => 'red', 'scale' => 120, 'shape' => 'star']]])->assertJsonValidationErrors(['brand.mark.color', 'brand.mark.scale', 'brand.mark.shape']);
    $this->putJson('/api/me/site', ['brand' => ['name' => str_repeat('x', 41)]])->assertJsonValidationErrors('brand.name');
});

it('keeps a business page\'s look: professional, bold or friendly', function () {
    storeSite();
    $this->getJson('/api/me/site')->assertOk()
        ->assertJsonPath('data.draft.business.look', 'professional')
        ->assertJsonPath('data.options.businessLooks', ['professional', 'bold', 'friendly']);
    $this->putJson('/api/me/site', ['type' => 'business', 'business' => ['look' => 'bold']])->assertOk()
        ->assertJsonPath('data.draft.business.look', 'bold');
    $this->putJson('/api/me/site', ['business' => ['look' => 'neon']])->assertJsonValidationErrors('business.look');
});

it('keeps a portfolio\'s look: studio, showcase or editorial', function () {
    storeSite();
    $this->getJson('/api/me/site')->assertOk()
        ->assertJsonPath('data.draft.portfolio.look', 'studio')
        ->assertJsonPath('data.options.portfolioLooks', ['studio', 'showcase', 'editorial']);
    $this->putJson('/api/me/site', ['type' => 'portfolio', 'portfolio' => ['look' => 'showcase']])->assertOk()
        ->assertJsonPath('data.draft.portfolio.look', 'showcase')
        ->assertJsonPath('data.draft.business.look', 'professional');
    $this->putJson('/api/me/site', ['portfolio' => ['look' => 'bold']])->assertJsonValidationErrors('portfolio.look');
});

it('keeps the style choices: fonts, corners, buttons, texture and spacing', function () {
    storeSite();
    $this->getJson('/api/me/site')->assertOk()
        ->assertJsonPath('data.draft.theme.font', 'auto')
        ->assertJsonPath('data.draft.theme.corners', 'auto')
        ->assertJsonPath('data.options.style.corners', ['auto', 'sharp', 'soft', 'round']);
    $this->putJson('/api/me/site', ['theme' => ['font' => 'editorial', 'corners' => 'sharp', 'buttons' => 'outline', 'texture' => 'grid', 'spacing' => 'airy']])->assertOk()
        ->assertJsonPath('data.draft.theme.font', 'editorial')
        ->assertJsonPath('data.draft.theme.corners', 'sharp')
        ->assertJsonPath('data.draft.theme.buttons', 'outline')
        ->assertJsonPath('data.draft.theme.texture', 'grid')
        ->assertJsonPath('data.draft.theme.spacing', 'airy');
    $this->putJson('/api/me/site', ['theme' => ['font' => 'comic']])->assertJsonValidationErrors('theme.font');
    $this->putJson('/api/me/site', ['theme' => ['corners' => 'wavy']])->assertJsonValidationErrors('theme.corners');
});

it('keeps the quick action button: on or off, its label, colour and where it leads', function () {
    storeSite();
    $this->putJson('/api/me/site', ['contact' => ['whatsapp' => '0803 123 4567']])->assertOk();

    $this->putJson('/api/me/site', ['quickAction' => ['on' => true, 'action' => 'whatsapp', 'label' => 'Chat with us', 'color' => '#25d366']])->assertOk()
        ->assertJsonPath('data.draft.quickAction.label', 'Chat with us')
        ->assertJsonPath('data.draft.quickAction.color', '#25D366')
        ->assertJsonPath('data.draft.quickAction.value', null);

    $this->putJson('/api/me/site', ['quickAction' => ['action' => 'instagram', 'value' => '@tundegadgets']])->assertOk()
        ->assertJsonPath('data.draft.quickAction.value', 'https://instagram.com/tundegadgets');
    $this->putJson('/api/me/site', ['quickAction' => ['action' => 'telegram', 'value' => 't.me/tunde_gadgets']])->assertOk()
        ->assertJsonPath('data.draft.quickAction.value', 'tunde_gadgets');
    $this->putJson('/api/me/site', ['quickAction' => ['action' => 'link', 'value' => 'http://example.com']])->assertJsonValidationErrors('quickAction.value');
    $this->putJson('/api/me/site', ['quickAction' => ['action' => 'call', 'value' => '12345']])->assertJsonValidationErrors('quickAction.value');
    // Instagram with no username can't be switched on.
    $this->putJson('/api/me/site', ['quickAction' => ['action' => 'instagram', 'value' => null]])->assertJsonValidationErrors('quickAction.value');

    $this->putJson('/api/me/site', ['quickAction' => ['on' => false, 'action' => 'instagram', 'value' => null]])->assertOk()
        ->assertJsonPath('data.draft.quickAction.on', false);
    $this->putJson('/api/me/site', ['quickAction' => ['color' => 'green']])->assertJsonValidationErrors('quickAction.color');
});

it('places photos on the page: their business photos or uploads, with the part to keep in view', function () {
    $site = storeSite();
    $this->getJson('/api/me/site')->assertOk()->assertJsonPath('data.draft.heroShade', null);

    $res = $this->putJson('/api/me/site', [
        'images' => ['hero' => ['kind' => 'upload', 'ref' => "sites/{$site->id}/hero.webp", 'x' => 30, 'y' => 70], 'about' => null],
        'heroShade' => 40,
    ])->assertOk()
        ->assertJsonPath('data.draft.images.hero.ref', "sites/{$site->id}/hero.webp")
        ->assertJsonPath('data.draft.images.hero.x', 30)
        ->assertJsonPath('data.draft.heroShade', 40);
    expect($res->json('data.draft.images.hero.url'))->toContain('hero.webp')
        ->and($res->json('data.draft.images'))->not->toHaveKey('about');

    $this->putJson('/api/me/site', ['images' => ['hero' => ['kind' => 'upload', 'ref' => 'sites/someone-else/x.webp']]])->assertJsonValidationErrors('images.hero');
    $this->putJson('/api/me/site', ['images' => ['hero' => ['kind' => 'shop', 'ref' => '999999']]])->assertJsonValidationErrors('images.hero');
    $this->putJson('/api/me/site', ['images' => ['banner' => ['kind' => 'upload', 'ref' => "sites/{$site->id}/x.webp"]]])->assertJsonValidationErrors('images.banner');
    $this->putJson('/api/me/site', ['images' => ['hero' => ['kind' => 'upload', 'ref' => "sites/{$site->id}/x.webp", 'x' => 120]]])->assertJsonValidationErrors('images.hero.x');
    $this->putJson('/api/me/site', ['heroShade' => 95])->assertJsonValidationErrors('heroShade');
});

it('shows the products the owner picks, in their order, and goes back to automatic', function () {
    storeSite();
    $this->getJson('/api/me/site')->assertOk()
        ->assertJsonPath('data.draft.picks', [])
        ->assertJsonPath('data.options.pickLimits.products', 12);

    $ids = $this->items->pluck('id');
    $someoneElses = Listing::where('status', ListingStatus::Active)->whereNotIn('id', $ids)->value('id');
    // Someone else's product and repeats are dropped; the owner's order is kept.
    $res = $this->putJson('/api/me/site', ['picks' => ['products' => array_values(array_filter([$ids[2], $ids[0], $ids[2], $someoneElses]))]])->assertOk();
    expect($res->json('data.draft.picks.products'))->toBe([$ids[2], $ids[0]])
        ->and(collect($res->json('data.draft.picked.products'))->pluck('id')->all())->toBe([$ids[2], $ids[0]]);

    // A picked product that's sold is left out quietly.
    Listing::whereKey($ids[2])->update(['status' => ListingStatus::Sold]);
    expect(collect($this->getJson('/api/me/site')->json('data.draft.picked.products'))->pluck('id')->all())->toBe([$ids[0]]);

    $this->putJson('/api/me/site', ['picks' => ['products' => null]])->assertOk()->assertJsonPath('data.draft.picks', []);
    $this->putJson('/api/me/site', ['picks' => ['products' => array_fill(0, 13, $ids[0])]])->assertJsonValidationErrors('picks.products');
});
