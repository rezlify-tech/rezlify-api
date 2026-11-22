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
    $this->getJson("/api/sites/adadesigns?preview={$token}")->assertOk()->assertJsonPath('data.mode', 'preview');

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
