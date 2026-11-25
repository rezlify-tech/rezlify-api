<?php

use App\Enums\ShopStatus;
use App\Enums\UserRole;
use App\Models\City;
use App\Models\Shop;
use App\Models\Site;
use App\Models\State;
use App\Models\User;
use App\Notifications\RezlifyEmail;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(StateCitySeeder::class);
    Notification::fake();
    config(['rezlify.admin_emails' => ['myrezlify@gmail.com'], 'rezlify.sites_domain' => 'rezlify.com',
        'rezlify.business_bank' => ['name' => 'Test Bank', 'account_number' => '0123456789', 'account_name' => 'REZLIFY LTD']]);

    $this->shop = siteBusiness('Ada Designs');
    $this->owner = $this->shop->user->fresh();

    $this->moderator = User::factory()->create();
    $this->moderator->forceFill(['role' => UserRole::Moderator])->save();
    $this->moderator = $this->moderator->fresh();
    $this->admin = User::factory()->create();
    $this->admin->forceFill(['role' => UserRole::Admin])->save();
    $this->admin = $this->admin->fresh();
});

/** An approved business page for a new owner. */
function siteBusiness(string $name): Shop
{
    $st = State::where('slug', 'lagos')->first() ?? State::first();
    $shop = new Shop([
        'name' => $name,
        'description' => 'Logos, flyers and brand kits for small businesses.',
        'kind' => 'shop',
        'state_id' => $st->id,
        'city_id' => City::where('state_id', $st->id)->value('id'),
        'address' => '12 Allen Avenue, Ikeja',
    ]);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();

    return $shop->load('user');
}

function siteEmails(?User $user, string $kind)
{
    return $user
        ? Notification::sent($user, RezlifyEmail::class)->filter(fn ($n) => $n->kind === $kind)
        : collect();
}

/** The owner starts a page, edits it and sends it for review; staff approve; the owner pays; staff confirm. */
function siteLive(): Site
{
    Sanctum::actingAs(test()->owner);
    // Start one, unless the test already has.
    if (! Site::exists()) {
        test()->postJson('/api/me/site', ['name' => 'adadesigns'])->assertCreated();
    }
    test()->putJson('/api/me/site', ['headline' => 'Brands that look the part'])->assertOk();
    test()->postJson('/api/me/site/submit')->assertOk();

    $site = Site::first();
    Sanctum::actingAs(test()->moderator);
    test()->postJson("/api/admin/sites/{$site->id}/approve")->assertOk();

    Sanctum::actingAs(test()->owner);
    test()->postJson('/api/me/site/payment', ['payer_name' => 'Ada Okafor'])->assertCreated();

    Sanctum::actingAs(test()->admin);
    test()->postJson("/api/admin/sites/{$site->id}/payment/confirm")->assertOk();

    return $site->fresh();
}

it('checks names: rules, reserved words and taken ones', function () {
    $this->getJson('/api/sites/name-check?name=ab')->assertJsonPath('available', false);
    $this->getJson('/api/sites/name-check?name=meet')->assertJsonPath('available', false);
    $this->getJson('/api/sites/name-check?name=my-rezlify-shop')->assertJsonPath('available', false);
    $this->getJson('/api/sites/name-check?name=-ada')->assertJsonPath('available', false);
    $this->getJson('/api/sites/name-check?name=AdaDesigns')->assertJsonPath('available', true)->assertJsonPath('name', 'adadesigns');

    Sanctum::actingAs($this->owner);
    $this->postJson('/api/me/site', ['name' => 'adadesigns'])->assertCreated()->assertJsonPath('data.state', 'draft');

    $this->getJson('/api/sites/name-check?name=adadesigns')->assertJsonPath('available', true); // their own
    Sanctum::actingAs(siteBusiness('Other')->user);
    $this->getJson('/api/sites/name-check?name=adadesigns')->assertJsonPath('available', false);
});

it('holds a name for 12 hours, then lets it go if the page was never sent for review', function () {
    Sanctum::actingAs($this->owner);
    $this->postJson('/api/me/site', ['name' => 'adadesigns'])->assertCreated();

    $this->travel(13)->hours();
    $this->artisan('sites:tidy')->assertSuccessful();
    expect(Site::first()->name)->toBeNull();

    // The owner is offered the old name back.
    $this->getJson('/api/me/site')->assertJsonPath('data.releasedName', 'adadesigns')->assertJsonPath('data.name', null);

    Sanctum::actingAs(siteBusiness('Other')->user);
    $this->getJson('/api/sites/name-check?name=adadesigns')->assertJsonPath('available', true);
});

it('fills a new page from the business, and tidies what the owner types', function () {
    Sanctum::actingAs($this->owner);
    $this->postJson('/api/me/site', ['name' => 'adadesigns'])->assertCreated()
        ->assertJsonPath('data.draft.about', 'Logos, flyers and brand kits for small businesses.')
        ->assertJsonPath('data.draft.theme.color', 'green');

    $this->putJson('/api/me/site', [
        'theme' => ['color' => 'ocean', 'mode' => 'dark'],
        'contact' => ['whatsapp' => '+234 803 123 4567'],
        'socials' => ['instagram' => '@adadesigns', 'x' => 'https://twitter.com/adadesigns'],
        'sections' => [['key' => 'reviews', 'on' => true], ['key' => 'products', 'on' => false]],
    ])->assertOk()
        ->assertJsonPath('data.draft.theme.color', 'ocean')
        ->assertJsonPath('data.draft.theme.mode', 'dark')
        ->assertJsonPath('data.draft.contact.whatsapp', '08031234567')
        ->assertJsonPath('data.draft.socials.instagram', 'https://instagram.com/adadesigns')
        ->assertJsonPath('data.draft.socials.x', 'https://twitter.com/adadesigns')
        ->assertJsonPath('data.draft.sections.0.key', 'reviews')
        ->assertJsonPath('data.draft.sections.1.on', false);

    $this->putJson('/api/me/site', ['theme' => ['color' => 'neon']])->assertJsonValidationErrors('theme.color');
    $this->putJson('/api/me/site', ['socials' => ['instagram' => 'https://tiktok.com/@ada']])->assertJsonValidationErrors('socials.instagram');
    $this->putJson('/api/me/site', ['contact' => ['phone' => '12345']])->assertJsonValidationErrors('contact.phone');
});

it('is private until approved and paid, then public', function () {
    Sanctum::actingAs($this->owner);
    $this->postJson('/api/me/site', ['name' => 'adadesigns'])->assertCreated();

    // The owner sees their draft; nobody else sees anything.
    $this->getJson('/api/sites/adadesigns')->assertOk()->assertJsonPath('data.mode', 'preview');
    $this->app['auth']->forgetGuards();
    $this->getJson('/api/sites/adadesigns')->assertNotFound();

    $site = siteLive();
    expect($site->isLive())->toBeTrue();
    expect(siteEmails($this->owner, 'site_paid'))->toHaveCount(1);

    $this->app['auth']->forgetGuards();
    $this->getJson('/api/sites/adadesigns')->assertOk()
        ->assertJsonPath('data.mode', 'live')
        ->assertJsonPath('data.content.headline', 'Brands that look the part')
        ->assertJsonPath('data.shop.slug', $this->shop->slug);
});

it('can\'t take payment before staff approve the page', function () {
    Sanctum::actingAs($this->owner);
    $this->postJson('/api/me/site', ['name' => 'adadesigns'])->assertCreated();
    $this->postJson('/api/me/site/payment')->assertStatus(409);
});

it('checks every change before it goes live, and keeps the approved version up meanwhile', function () {
    siteLive();

    Sanctum::actingAs($this->owner);
    $this->putJson('/api/me/site', ['headline' => 'Something not allowed'])->assertOk();
    $this->postJson('/api/me/site/submit')->assertOk()->assertJsonPath('data.state', 'live_changes_in_review');

    $this->app['auth']->forgetGuards();
    $this->getJson('/api/sites/adadesigns')->assertJsonPath('data.content.headline', 'Brands that look the part');

    $site = Site::first();
    Sanctum::actingAs($this->moderator);
    $this->postJson("/api/admin/sites/{$site->id}/reject", ['reason' => 'Please use a clearer headline.'])->assertOk();
    expect(siteEmails($this->owner, 'site_rejected'))->toHaveCount(1);

    $this->app['auth']->forgetGuards();
    $this->getJson('/api/sites/adadesigns')->assertJsonPath('data.content.headline', 'Brands that look the part');

    Sanctum::actingAs($this->owner);
    $this->putJson('/api/me/site', ['headline' => 'Brand kits for small businesses'])->assertOk();
    $this->postJson('/api/me/site/submit')->assertOk();
    Sanctum::actingAs($this->moderator);
    $this->postJson("/api/admin/sites/{$site->id}/approve")->assertOk();

    $this->app['auth']->forgetGuards();
    $this->getJson('/api/sites/adadesigns')->assertJsonPath('data.content.headline', 'Brand kits for small businesses');
});

it('changes the address on approval, and the old one forwards', function () {
    siteLive();

    Sanctum::actingAs($this->owner);
    $this->patchJson('/api/me/site/name', ['name' => 'ada-studio'])->assertOk()->assertJsonPath('data.requestedName', 'ada-studio');
    $this->postJson('/api/me/site/submit')->assertOk();

    // Until approved, the old address is still the page.
    $this->app['auth']->forgetGuards();
    $this->getJson('/api/sites/adadesigns')->assertOk()->assertJsonPath('data.name', 'adadesigns');

    Sanctum::actingAs($this->moderator);
    $this->postJson('/api/admin/sites/'.Site::first()->id.'/approve')->assertOk();

    $this->app['auth']->forgetGuards();
    $this->getJson('/api/sites/adadesigns')->assertOk()->assertJsonPath('redirectTo', 'ada-studio');
    $this->getJson('/api/sites/ada-studio')->assertOk()->assertJsonPath('data.mode', 'live');
});

it('shares a draft with a link that lasts 15 minutes', function () {
    Sanctum::actingAs($this->owner);
    $this->postJson('/api/me/site', ['name' => 'adadesigns'])->assertCreated();
    $url = $this->postJson('/api/me/site/preview-link')->assertOk()->json('url');
    $token = explode('preview=', $url)[1];
    expect($url)->toStartWith('https://adadesigns.rezlify.com/?preview=');

    $this->app['auth']->forgetGuards();
    $expires = $this->getJson("/api/sites/adadesigns?preview={$token}")->assertOk()->assertJsonPath('data.mode', 'preview')->json('data.previewExpiresAt');
    expect(\Illuminate\Support\Carbon::parse($expires)->diffInMinutes(now(), true))->toBeGreaterThan(14)->toBeLessThanOrEqual(15);

    $this->travel(16)->minutes();
    $this->getJson("/api/sites/adadesigns?preview={$token}")->assertNotFound();
});

it('only lets staff with the right permission review and confirm', function () {
    Sanctum::actingAs($this->owner);
    $this->postJson('/api/me/site', ['name' => 'adadesigns'])->assertCreated();
    $this->postJson('/api/me/site/submit')->assertOk();

    $site = Site::first();
    // Not for ordinary users.
    $this->postJson("/api/admin/sites/{$site->id}/approve")->assertNotFound();

    Sanctum::actingAs($this->moderator);
    $this->getJson('/api/admin/sites?status=review')->assertOk()->assertJsonPath('counts.review', 1)->assertJsonPath('data.0.name', 'adadesigns');
});

it('reminds before it ends, and goes offline when it lapses', function () {
    $site = siteLive();

    $this->travelTo($site->paid_until->copy()->subDays(6)->setTime(10, 0));
    $this->artisan('sites:remind')->assertSuccessful();
    $this->artisan('sites:remind')->assertSuccessful();
    expect(siteEmails($this->owner, 'site_ending_7'))->toHaveCount(1);

    $this->travelTo($site->paid_until->copy()->addDays(1)->setTime(10, 0));
    $this->app['auth']->forgetGuards();
    $this->getJson('/api/sites/adadesigns')->assertNotFound();
});

it('takes testimonials with a photo and social link, highlights, offers, a gallery, FAQ and a closing band', function () {
    \Illuminate\Support\Facades\Storage::fake('public');
    config(['rezlify.listings.disk' => 'public']);
    $photo = new \App\Models\ShopPhoto(['shop_id' => $this->shop->id, 'path' => 'shops/1/a.jpg', 'width' => 800, 'height' => 600, 'is_cover' => true, 'sort_order' => 0]);
    $photo->save();

    Sanctum::actingAs($this->owner);
    $this->postJson('/api/me/site', ['name' => 'adadesigns'])->assertCreated();

    $path = $this->post('/api/me/site/photos', ['photo' => \Illuminate\Http\UploadedFile::fake()->image('bisi.jpg', 400, 400)], ['Accept' => 'application/json'])
        ->assertCreated()->json('path');
    expect($path)->toStartWith('sites/'.Site::first()->id.'/');

    $this->putJson('/api/me/site', [
        'highlights' => [['value' => '6+', 'label' => 'years in business'], ['value' => '500+', 'label' => 'happy clients']],
        'offerings' => [['title' => 'Logo design', 'description' => 'Three ideas, two rounds of changes.', 'price' => 25000, 'from' => true]],
        'gallery' => [$photo->id],
        'testimonials' => [[
            'name' => 'Bisi Bello', 'role' => 'Owner, Sweet Crumbs', 'quote' => 'Quick, clear and the logo is perfect.',
            'photo' => $path, 'rating' => 5, 'social' => ['network' => 'instagram', 'handle' => '@sweetcrumbs'],
        ]],
        'faq' => [['q' => 'How long does a logo take?', 'a' => 'About five working days.']],
        'cta' => ['title' => 'Ready to look the part?', 'text' => 'Tell us about your business.', 'button' => 'whatsapp'],
    ])->assertOk()
        ->assertJsonPath('data.draft.highlights.1.value', '500+')
        ->assertJsonPath('data.draft.offerings.0.price', 25000)
        ->assertJsonPath('data.draft.galleryPhotos.0.id', $photo->id)
        ->assertJsonPath('data.draft.testimonials.0.social.url', 'https://instagram.com/sweetcrumbs')
        ->assertJsonPath('data.draft.testimonials.0.rating', 5)
        ->assertJsonPath('data.draft.faq.0.a', 'About five working days.')
        ->assertJsonPath('data.draft.cta.button', 'whatsapp');

    expect(Site::first()->draft['testimonials'][0]['photo'])->toBe($path);

    // Only this page's own uploads, only their own photos, and within the limits.
    $this->putJson('/api/me/site', ['testimonials' => [['name' => 'X', 'quote' => 'Someone else\'s photo here.', 'photo' => 'sites/other/x.jpg']]])
        ->assertJsonValidationErrors('testimonials.0.photo');
    $this->putJson('/api/me/site', ['gallery' => [999999]])->assertJsonValidationErrors('gallery');
    $this->putJson('/api/me/site', ['highlights' => array_fill(0, 5, ['value' => '1', 'label' => 'x'])])->assertJsonValidationErrors('highlights');
    $this->putJson('/api/me/site', ['testimonials' => [['name' => 'Ada', 'quote' => 'Short']]])->assertJsonValidationErrors('testimonials.0.quote');
});

it('adds the new sections to pages made before them', function () {
    Sanctum::actingAs($this->owner);
    $this->postJson('/api/me/site', ['name' => 'adadesigns'])->assertCreated();

    // An older draft: only the first sections, none of the new fields.
    $site = Site::first();
    $old = $site->draft;
    $old['sections'] = [['key' => 'about', 'on' => true], ['key' => 'products', 'on' => true], ['key' => 'contact', 'on' => true]];
    unset($old['type'], $old['testimonials'], $old['faq'], $old['highlights'], $old['offerings'], $old['gallery'], $old['cta'], $old['featured'], $old['dealsUnder']);
    unset($old['theme']['grid'], $old['theme']['strip']);
    $site->forceFill(['draft' => $old])->save();

    $keys = collect($this->getJson('/api/me/site')->assertOk()->json('data.draft.sections'))->pluck('key');
    expect($keys)->toContain('testimonials', 'faq', 'highlights', 'cta')
        ->and($keys->first())->toBe('about')
        ->and($keys->last())->toBe('contact');
    $this->getJson('/api/me/site')->assertJsonPath('data.draft.testimonials', [])
        ->assertJsonPath('data.draft.type', 'business')
        ->assertJsonPath('data.draft.theme.grid', true);
});

it('gives staff a link to the version waiting for review, without touching the owner\'s draft or preview link', function () {
    $site = siteLive();
    Sanctum::actingAs($this->owner);
    $this->putJson('/api/me/site', ['headline' => 'Waiting for review'])->assertOk();
    $this->postJson('/api/me/site/submit')->assertOk();
    $this->putJson('/api/me/site', ['headline' => 'Still editing'])->assertOk();

    Sanctum::actingAs($this->moderator);
    $res = $this->postJson("/api/admin/sites/{$site->id}/review-link")->assertOk()->assertJsonPath('shows', 'submitted');
    $token = explode('preview=', $res->json('url'))[1];

    $this->app['auth']->forgetGuards();
    $this->getJson("/api/sites/adadesigns?preview={$token}")->assertOk()
        ->assertJsonPath('data.mode', 'preview')
        ->assertJsonPath('data.reviewing', true)
        ->assertJsonPath('data.content.headline', 'Waiting for review');
    // Everyone else still sees the live version.
    $this->getJson('/api/sites/adadesigns')->assertJsonPath('data.content.headline', 'Brands that look the part');

    $this->travel(61)->minutes();
    $this->getJson("/api/sites/adadesigns?preview={$token}")->assertJsonPath('data.mode', 'live');

    // Only staff who review businesses.
    Sanctum::actingAs($this->owner);
    $this->postJson("/api/admin/sites/{$site->id}/review-link")->assertNotFound();
});

it('takes a ready-made colour or the owner\'s own colour code', function () {
    Sanctum::actingAs($this->owner);
    $this->postJson('/api/me/site', ['name' => 'adadesigns'])->assertCreated();

    $this->putJson('/api/me/site', ['theme' => ['color' => 'orange']])->assertOk()
        ->assertJsonPath('data.draft.theme.accent', '#F68B1E');
    $this->putJson('/api/me/site', ['theme' => ['color' => '#a1b2c3']])->assertOk()
        ->assertJsonPath('data.draft.theme.color', '#A1B2C3')
        ->assertJsonPath('data.draft.theme.accent', '#A1B2C3');
    $this->putJson('/api/me/site', ['theme' => ['color' => '#12345']])->assertJsonValidationErrors('theme.color');
    $this->putJson('/api/me/site', ['theme' => ['color' => 'red; background:url(x)']])->assertJsonValidationErrors('theme.color');
    expect(count($this->getJson('/api/me/site')->json('data.options.colors')))->toBe(18);
});

it('lets the owner take back a released name in one go if nobody took it', function () {
    Sanctum::actingAs($this->owner);
    $this->postJson('/api/me/site', ['name' => 'adadesigns'])->assertCreated();
    $this->travel(13)->hours();
    $this->artisan('sites:tidy')->assertSuccessful();

    $this->patchJson('/api/me/site/name', ['name' => 'adadesigns'])->assertOk()
        ->assertJsonPath('data.name', 'adadesigns')
        ->assertJsonPath('data.releasedName', null);
});

it('keeps the template, each section\'s design, and the badges, steps and areas', function () {
    Sanctum::actingAs($this->owner);
    $this->postJson('/api/me/site', ['name' => 'adadesigns'])->assertCreated()
        ->assertJsonPath('data.draft.template', null)
        ->assertJsonPath('data.options.templates', ['svc-clean', 'svc-bold', 'svc-booking', 'shop-atelier', 'shop-market', 'shop-fresh']);

    // Templates are for business websites (a business that only sells starts as a store).
    $res = $this->putJson('/api/me/site', [
        'type' => 'business',
        'template' => 'svc-bold',
        'heroDesign' => 'split',
        'badges' => ['  Licensed and insured ', 'Licensed and insured', '', '10-year warranty'],
        'steps' => [['title' => 'Tell us what you need', 'text' => 'Send a request.'], ['title' => 'We come and fix it', 'text' => null]],
        'areas' => ['Lekki', 'Ajah', 'Lekki'],
        'sections' => [['key' => 'offerings', 'on' => true, 'design' => 'tiles'], ['key' => 'faq', 'on' => true, 'design' => 'tiles']],
    ])->assertOk()
        ->assertJsonPath('data.draft.template', 'svc-bold')
        ->assertJsonPath('data.draft.heroDesign', 'split')
        ->assertJsonPath('data.draft.badges', ['Licensed and insured', '10-year warranty'])
        ->assertJsonPath('data.draft.areas', ['Lekki', 'Ajah'])
        ->assertJsonPath('data.draft.steps.1.text', null)
        ->assertJsonPath('data.draft.sections.0.design', 'tiles');
    // A design the section doesn't have is dropped (the template decides).
    expect($res->json('data.draft.sections.1'))->not->toHaveKey('design');

    $this->putJson('/api/me/site', ['template' => 'neon'])->assertJsonValidationErrors('template');
    $this->putJson('/api/me/site', ['heroDesign' => 'tiles'])->assertJsonValidationErrors('heroDesign');
    $this->putJson('/api/me/site', ['steps' => array_fill(0, 5, ['title' => 'x'])])->assertJsonValidationErrors('steps');
    $this->putJson('/api/me/site', ['template' => null])->assertOk()->assertJsonPath('data.draft.template', null);
});

it('keeps a stock photo library by trade that templates and the photo picker use', function () {
    \Illuminate\Support\Facades\Storage::fake(\App\Support\ImageStore::disk());
    $image = fn () => \Illuminate\Http\UploadedFile::fake()->image('photo.jpg', 1600, 900);

    // Staff add photos: one for plumbers, one for any business.
    Sanctum::actingAs($this->moderator);
    $this->post('/api/admin/stock-photos', ['photo' => $image(), 'trade' => 'plumber', 'alt' => 'Plumber fixing a sink'], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.trade', 'plumber')
        ->assertJsonPath('data.group', 'home-building');
    $general = $this->post('/api/admin/stock-photos', ['photo' => $image(), 'alt' => 'Smiling team'], ['Accept' => 'application/json'])
        ->assertCreated()->json('data.id');
    $this->post('/api/admin/stock-photos', ['photo' => $image(), 'trade' => 'astronaut'], ['Accept' => 'application/json'])->assertJsonValidationErrors('trade');
    $this->getJson('/api/admin/stock-photos?trade=any')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.counts.plumber', 1);

    // This business isn't a plumber: it gets the general photo only.
    Sanctum::actingAs($this->owner);
    // Admin areas don't exist for people who aren't staff.
    $this->getJson('/api/admin/stock-photos')->assertNotFound();
    $this->postJson('/api/me/site', ['name' => 'adadesigns'])->assertCreated()
        ->assertJsonCount(1, 'data.options.stockPhotos');
    $this->putJson('/api/me/site', ['type' => 'business', 'template' => 'svc-clean', 'images' => ['hero' => ['kind' => 'stock', 'ref' => (string) $general]]])->assertOk()
        ->assertJsonPath('data.draft.images.hero.kind', 'stock')
        ->assertJsonCount(1, 'data.draft.stockPhotos');

    // Taken out of the library: it can't be chosen again.
    Sanctum::actingAs($this->moderator);
    $this->patchJson("/api/admin/stock-photos/{$general}", ['active' => false])->assertOk()->assertJsonPath('data.active', false);
    Sanctum::actingAs($this->owner);
    $this->putJson('/api/me/site', ['images' => ['hero' => ['kind' => 'stock', 'ref' => (string) $general]]])->assertJsonValidationErrors('images.hero');
});

it('takes requests from a live website\'s form, emails the owner and lists them in the dashboard', function () {
    Sanctum::actingAs($this->owner);
    $this->postJson('/api/me/site', ['name' => 'adadesigns'])->assertCreated();
    // Not live yet: no requests.
    $this->app['auth']->forgetGuards();
    $this->postJson('/api/sites/adadesigns/requests', ['name' => 'Tolu', 'phone' => '08031234567'])->assertNotFound();

    $site = siteLive();
    // If this fails, the message says which part of "live" is missing.
    expect([
        'published' => $site->published !== null,
        'paid' => $site->isPaid(),
        'not suspended' => $site->suspended_at === null,
        'name' => $site->name,
        'business live' => (bool) $site->shop?->isLive(),
    ])->toBe(['published' => true, 'paid' => true, 'not suspended' => true, 'name' => 'adadesigns', 'business live' => true]);
    $this->app['auth']->forgetGuards();
    $form = ['service' => 'Logo design', 'name' => '  Tolu   Ade ', 'phone' => '+234 803 123 4567', 'area' => 'Ikeja', 'details' => "A logo\nand flyers"];
    $res = $this->postJson('/api/sites/adadesigns/requests', $form);
    expect($res->status())->toBe(201, (string) $res->getContent());
    $this->postJson('/api/sites/adadesigns/requests', ['name' => 'Tolu', 'phone' => '12345'])->assertJsonValidationErrors('phone');
    // A bot fills the hidden field: accepted quietly, nothing kept.
    $this->postJson('/api/sites/adadesigns/requests', [...$form, 'website' => 'http://spam.example'])->assertCreated();
    expect(\App\Models\SiteLead::count())->toBe(1);
    Notification::assertSentTo($this->owner, RezlifyEmail::class, fn ($n) => $n->kind === 'site_lead');

    Sanctum::actingAs($this->owner);
    $this->getJson('/api/me/site')->assertJsonPath('data.unreadRequests', 1);
    $lead = $this->getJson('/api/me/site/requests')->assertOk()
        ->assertJsonPath('data.0.name', 'Tolu Ade')
        ->assertJsonPath('data.0.phone', '08031234567')
        ->assertJsonPath('data.0.details', "A logo\nand flyers")
        ->assertJsonPath('meta.counts.open', 1)
        ->assertJsonPath('meta.unread', 1)
        ->json('data.0.id');

    $this->patchJson("/api/me/site/requests/{$lead}", ['read' => true, 'status' => 'won'])->assertOk()->assertJsonPath('data.status', 'won');
    $this->getJson('/api/me/site/requests')->assertJsonCount(0, 'data')->assertJsonPath('meta.unread', 0);
    $this->getJson('/api/me/site/requests?status=won')->assertJsonCount(1, 'data');
    $this->patchJson("/api/me/site/requests/{$lead}", ['status' => 'maybe'])->assertJsonValidationErrors('status');

    // Someone else's request can't be touched.
    Sanctum::actingAs(siteBusiness('Other')->user);
    $this->patchJson("/api/me/site/requests/{$lead}", ['status' => 'spam'])->assertNotFound();
});

it('keeps the words the owner changed on a template, and the ones they hid', function () {
    Sanctum::actingAs($this->owner);
    $this->postJson('/api/me/site', ['name' => 'adadesigns'])->assertCreated()->assertJsonPath('data.draft.texts', []);
    $res = $this->putJson('/api/me/site', ['texts' => ['offerings/title' => '  What we design ', 'trust/payment' => null]])->assertOk();
    expect($res->json('data.draft.texts'))->toBe(['offerings/title' => 'What we design', 'trust/payment' => null]);
    $this->putJson('/api/me/site', ['texts' => ['Bad Key!' => 'x']])->assertJsonValidationErrors('texts');
    $this->putJson('/api/me/site', ['texts' => ['hero/intro' => str_repeat('x', 301)]])->assertJsonValidationErrors('texts.hero/intro');
});

it('saves a price list, and prices counted items from the live one', function () {
    Sanctum::actingAs($this->owner);
    $this->postJson('/api/me/site', ['name' => 'adadesigns'])->assertCreated();
    $list = ['on' => true, 'dates' => true, 'handover' => ['pickup', 'dropoff', 'nonsense'], 'groups' => [
        ['name' => 'Wash & iron', 'items' => [['name' => 'Shirt', 'price' => 500, 'unit' => 'per piece'], ['name' => ' shirt ', 'price' => 900], ['name' => 'Duvet', 'price' => null]]],
        ['name' => 'Dry clean', 'items' => [['name' => 'Shirt', 'price' => 1200]]],
    ]];
    $this->putJson('/api/me/site', ['priceList' => $list])->assertJsonValidationErrors('priceList.handover.2');
    $list['handover'] = ['pickup', 'dropoff'];
    $this->putJson('/api/me/site', ['priceList' => $list])->assertOk()
        // The repeated "shirt" in a group goes; the same name in another group stays.
        ->assertJsonCount(2, 'data.draft.priceList.groups.0.items')
        ->assertJsonPath('data.draft.priceList.groups.1.items.0.price', 1200);

    $site = siteLive();
    $this->app['auth']->forgetGuards();
    $send = fn (array $extra) => test()->postJson('/api/sites/adadesigns/requests', ['name' => 'Tolu', 'phone' => '08031234567', ...$extra]);

    // The browser's prices don't count: the live list does. Unknown items are dropped.
    $send(['items' => [
        ['group' => 'Wash & iron', 'name' => 'Shirt', 'qty' => 5, 'price' => 1],
        ['group' => 'Dry clean', 'name' => 'Shirt', 'qty' => 2],
        ['group' => 'Wash & iron', 'name' => 'Duvet', 'qty' => 1],
        ['group' => 'Wash & iron', 'name' => 'Sofa', 'qty' => 3],
    ], 'handover' => 'pickup', 'date' => now()->addDays(2)->toDateString()])->assertCreated();
    $send(['items' => [['name' => 'Sofa', 'qty' => 1]]])->assertStatus(422);
    $send(['items' => [['group' => 'Dry clean', 'name' => 'Shirt', 'qty' => 1]], 'date' => now()->subDay()->toDateString()])->assertJsonValidationErrors('date');

    Notification::assertSentTo($this->owner, RezlifyEmail::class, fn ($n) => $n->kind === 'site_lead');
    Sanctum::actingAs($this->owner);
    $this->getJson('/api/me/site/requests')->assertOk()
        ->assertJsonCount(3, 'data.0.items')
        ->assertJsonPath('data.0.items.0.price', 500)
        ->assertJsonPath('data.0.estimate', 5 * 500 + 2 * 1200)
        ->assertJsonPath('data.0.estimatePartial', true)
        ->assertJsonPath('data.0.handover', 'pickup')
        ->assertJsonPath('data.0.wantedOn', now()->addDays(2)->toDateString());
});

it('asks the trade\'s own questions on the request form, with photos', function () {
    \Illuminate\Support\Facades\Storage::fake('public');
    $this->shop->forceFill(['trade' => 'electrician'])->save();
    Sanctum::actingAs($this->owner);
    $this->postJson('/api/me/site', ['name' => 'adadesigns'])->assertCreated();
    $this->putJson('/api/me/site', ['type' => 'business', 'template' => 'svc-clean'])->assertOk()
        ->assertJsonPath('data.draft.requestForms.electrician.fields.0.key', 'property');

    siteLive();
    $this->app['auth']->forgetGuards();
    $base = ['name' => 'Tolu', 'phone' => '08031234567', 'trade' => 'electrician', 'details' => 'Sockets sparking'];

    // Required questions are checked, with their own names.
    $this->postJson('/api/sites/adadesigns/requests', [...$base, 'answers' => ['property' => 'Castle']])
        ->assertJsonValidationErrors(['answers.property', 'answers.urgency']);

    // Multipart with photos: the fields come in one JSON payload.
    $payload = json_encode([...$base, 'answers' => ['property' => 'Flat', 'urgency' => 'This week', 'invented' => 'x']]);
    $this->post('/api/sites/adadesigns/requests', [
        'payload' => $payload,
        'photos' => [\Illuminate\Http\UploadedFile::fake()->image('a.jpg', 800, 600), \Illuminate\Http\UploadedFile::fake()->image('b.jpg', 800, 600)],
    ], ['Accept' => 'application/json'])->assertCreated();

    // A trade they don't do is ignored.
    $this->postJson('/api/sites/adadesigns/requests', [...$base, 'phone' => '08039999999', 'trade' => 'mechanic', 'answers' => ['vehicle' => 'Camry']])->assertCreated();

    Sanctum::actingAs($this->owner);
    $list = $this->getJson('/api/me/site/requests')->assertOk();
    $withPhotos = collect($list->json('data'))->firstWhere('phone', '08031234567');
    expect($withPhotos['trade'])->toBe('Electrician')
        ->and(collect($withPhotos['answers'])->pluck('value', 'key')->all())->toBe(['property' => 'Flat', 'urgency' => 'This week'])
        ->and($withPhotos['photos'])->toHaveCount(2);
    expect(collect($list->json('data'))->firstWhere('phone', '08039999999')['answers'])->toBe([]);
});

it('keeps each template to its own kind of website', function () {
    Sanctum::actingAs($this->owner);
    $this->postJson('/api/me/site', ['name' => 'adadesigns'])->assertCreated();

    $this->putJson('/api/me/site', ['type' => 'store', 'template' => 'shop-atelier'])->assertOk()->assertJsonPath('data.draft.template', 'shop-atelier');
    // A services template on a store is dropped, and so is a shop template when the type changes.
    $this->putJson('/api/me/site', ['template' => 'svc-clean'])->assertOk()->assertJsonPath('data.draft.template', null);
    $this->putJson('/api/me/site', ['template' => 'shop-atelier'])->assertOk();
    $this->putJson('/api/me/site', ['type' => 'business'])->assertOk()->assertJsonPath('data.draft.template', null);
    $this->putJson('/api/me/site', ['template' => 'shop-nope'])->assertJsonValidationErrors('template');
});
