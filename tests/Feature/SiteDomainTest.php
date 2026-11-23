<?php

use App\Enums\ShopStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Api\SiteController;
use App\Models\City;
use App\Models\Shop;
use App\Models\Site;
use App\Models\State;
use App\Models\User;
use App\Notifications\RezlifyEmail;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(StateCitySeeder::class);
    Notification::fake();
    config([
        'rezlify.sites_domain' => 'rezlify.com',
        'rezlify.admin_emails' => ['myrezlify@gmail.com'],
        'services.vercel' => ['token' => 'test-token', 'project_id' => 'prj_web', 'team_id' => 'team_rz'],
    ]);

    // Vercel: DNS not set up yet until the test says so.
    $this->dnsReady = false;
    $this->vercelCalls = [];
    Http::fake(function (HttpRequest $request) {
        $this->vercelCalls[] = $request->method().' '.$request->url();
        $url = $request->url();
        if ($request->method() === 'POST' && str_contains($url, '/v10/projects/prj_web/domains')) {
            return Http::response(['name' => $request['name'], 'verified' => true]);
        }
        if ($request->method() === 'DELETE') {
            return Http::response([]);
        }
        if (str_contains($url, '/v9/projects/prj_web/domains/')) {
            return Http::response(['verified' => true, 'verification' => []]);
        }
        if (str_contains($url, '/v6/domains/www.')) {
            return Http::response(['misconfigured' => ! $this->dnsReady, 'recommendedCNAME' => [['rank' => 1, 'value' => 'abc.vercel-dns-017.com.']]]);
        }
        if (str_contains($url, '/v6/domains/')) {
            return Http::response(['misconfigured' => ! $this->dnsReady, 'recommendedIPv4' => [['rank' => 1, 'value' => ['216.198.79.1']]]]);
        }

        return Http::response([], 404);
    });

    $st = State::where('slug', 'lagos')->first() ?? State::first();
    $shop = new Shop(['name' => 'Ada Designs', 'kind' => 'shop', 'state_id' => $st->id, 'city_id' => City::where('state_id', $st->id)->value('id')]);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    $this->domainOwner = $shop->user->fresh();
});

function domainSiteLive(): Site
{
    Sanctum::actingAs(test()->domainOwner);
    test()->postJson('/api/me/site', ['name' => 'adadesigns'])->assertCreated();
    test()->postJson('/api/me/site/submit')->assertOk();
    $site = Site::first();
    $staff = User::factory()->create();
    $staff->forceFill(['role' => UserRole::Admin])->save();
    Sanctum::actingAs($staff->fresh());
    test()->postJson("/api/admin/sites/{$site->id}/approve")->assertOk();
    test()->postJson("/api/admin/sites/{$site->id}/payment/confirm")->assertOk();
    Sanctum::actingAs(test()->domainOwner);

    return $site->fresh();
}

it('tidies what people type as a domain, and refuses ours', function () {
    expect(SiteController::cleanDomain('https://www.AdaDesigns.com/about'))->toBe('adadesigns.com')
        ->and(SiteController::cleanDomain('shop.adadesigns.com.ng'))->toBe('shop.adadesigns.com.ng')
        ->and(SiteController::cleanDomain('ada.rezlify.com'))->toBeNull()
        ->and(SiteController::cleanDomain('my-site.vercel.app'))->toBeNull()
        ->and(SiteController::cleanDomain('not a domain'))->toBeNull()
        ->and(SiteController::cleanDomain('localhost'))->toBeNull();
});

it('connects their own domain: shows the records, then marks it connected and emails once DNS works', function () {
    $site = domainSiteLive();

    $res = $this->putJson('/api/me/site/domain', ['domain' => 'www.adadesigns.com'])->assertOk()
        ->assertJsonPath('data.domain', 'adadesigns.com')
        ->assertJsonPath('data.state', 'waiting')
        ->assertJsonPath('data.records.0.type', 'A')
        ->assertJsonPath('data.records.0.value', '216.198.79.1')
        ->assertJsonPath('data.records.1.name', 'www')
        ->assertJsonPath('data.records.1.value', 'abc.vercel-dns-017.com');
    expect(collect($this->vercelCalls)->filter(fn ($c) => str_starts_with($c, 'POST') && str_contains($c, '/v10/projects/prj_web/domains'))->count())->toBe(2);

    // Not working yet: visitors on that domain get nothing.
    $this->getJson('/api/sites/by-domain/adadesigns.com')->assertNotFound();

    // DNS added: the hourly check notices and tells them.
    $this->dnsReady = true;
    $this->artisan('sites:check-domains')->assertSuccessful();
    expect($site->fresh()->domain_verified_at)->not->toBeNull();
    Notification::assertSentTo($this->domainOwner, RezlifyEmail::class, fn ($n) => $n->kind === 'site_domain_connected');

    $this->app['auth']->forgetGuards();
    $this->getJson('/api/sites/by-domain/www.adadesigns.com')->assertOk()
        ->assertJsonPath('data.name', 'adadesigns')
        ->assertJsonPath('data.customDomain', 'adadesigns.com');

    Sanctum::actingAs($this->domainOwner);
    $this->getJson('/api/me/site/domain')->assertJsonPath('data.state', 'connected');
    $this->deleteJson('/api/me/site/domain')->assertOk()->assertJsonPath('data.domain', null);
    expect(collect($this->vercelCalls)->filter(fn ($c) => str_starts_with($c, 'DELETE'))->count())->toBe(2);
    $this->getJson('/api/sites/by-domain/adadesigns.com')->assertNotFound();
});

it('keeps one domain to one webpage, and refuses rezlify addresses', function () {
    domainSiteLive();
    $this->putJson('/api/me/site/domain', ['domain' => 'adadesigns.com'])->assertOk();
    $this->putJson('/api/me/site/domain', ['domain' => 'other.rezlify.com'])->assertJsonValidationErrors('domain');

    $st = State::first();
    $other = new Shop(['name' => 'Other', 'kind' => 'shop', 'state_id' => $st->id, 'city_id' => City::where('state_id', $st->id)->value('id')]);
    $other->user_id = User::factory()->create()->id;
    $other->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    Sanctum::actingAs($other->user->fresh());
    $this->postJson('/api/me/site', ['name' => 'otherbiz'])->assertCreated();
    $this->putJson('/api/me/site/domain', ['domain' => 'adadesigns.com'])->assertJsonValidationErrors('domain');
});

it('says so when connecting domains isn\'t set up', function () {
    config(['services.vercel.token' => null]);
    Sanctum::actingAs($this->domainOwner);
    $this->postJson('/api/me/site', ['name' => 'adadesigns'])->assertCreated();
    $this->putJson('/api/me/site/domain', ['domain' => 'adadesigns.com'])->assertStatus(503);
    $this->getJson('/api/me/site/domain')->assertOk()->assertJsonPath('data.available', false);
});
