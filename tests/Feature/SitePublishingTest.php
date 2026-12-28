<?php

use App\Models\Site;
use App\Models\SitePublishPayment;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\RezlifyEmail;
use App\Services\Payments\SitePublishPayments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function spUser(bool $free = false): User
{
    Setting::set('paid_publishing', 'on');
    $user = User::factory()->create();
    if ($free) {
        $user->forceFill(['publishing_free' => true])->save();
    }
    Sanctum::actingAs($user);

    return $user;
}

function spSite(string $name, string $title = 'Zuri'): Site
{
    test()->postJson('/api/me/site', ['template_key' => 'hearth', 'title' => $title, 'name' => $name])->assertCreated();

    return Site::firstWhere('name', $name);
}

function spFakePaystack(string $status = 'success', ?int $amount = null): void
{
    Http::fake([
        '*/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/abc123xyz', 'reference' => 'x']]),
        '*/transaction/verify/*' => fn ($request) => Http::response(['status' => true, 'data' => ['status' => $status, 'amount' => $amount ?? spAmountFor($request->url()), 'currency' => 'NGN', 'fees' => 14700]]),
    ]);
}

function spAmountFor(string $url): int
{
    $payment = SitePublishPayment::firstWhere('reference', basename(parse_url($url, PHP_URL_PATH)));

    return $payment ? $payment->amount : 0;
}

function spPay(array $ids): string
{
    return test()->postJson('/api/me/site/publish-payments', ['site_ids' => $ids])->assertCreated()->json('data.reference');
}

it('lets a free (team) account publish without paying', function () {
    spUser(true);
    spSite('teamsite');

    $this->postJson('/api/me/site/publish')->assertOk();
    expect(Site::firstWhere('name', 'teamsite')->published)->not->toBeNull();
});

it('asks an ordinary account to pay before its website goes live', function () {
    spUser();
    spSite('needspay');

    $this->postJson('/api/me/site/publish')->assertStatus(402)->assertJsonPath('payment_required', true)->assertJsonPath('price', 9800);
    expect(Site::firstWhere('name', 'needspay')->published)->toBeNull();
});

it('starts a payment worked out on the server: 9,800 naira for each website', function () {
    spUser();
    $a = spSite('firstpay');
    $b = spSite('secondpay');
    $c = spSite('thirdpay');
    spFakePaystack();

    $one = $this->postJson('/api/me/site/publish-payments', ['site_ids' => [$a->id]])->assertCreated();
    expect($one->json('data.amount'))->toBe(980000)->and($one->json('data.access_code'))->toBe('abc123xyz')->and($one->json('data.reference'))->toStartWith('PB-');

    $three = $this->postJson('/api/me/site/publish-payments', ['site_ids' => [$a->id, $b->id, $c->id, $a->id]])->assertCreated();
    expect($three->json('data.amount'))->toBe(2940000);
});

it('puts the website live for six months once Paystack says the money arrived, and only once', function () {
    Notification::fake();
    $user = spUser();
    $site = spSite('payme');
    spFakePaystack();
    $reference = spPay([$site->id]);

    $this->postJson("/api/me/site/publish-payments/$reference/check")->assertOk()->assertJsonPath('data.status', 'paid');
    $this->postJson("/api/me/site/publish-payments/$reference/check")->assertOk();

    $site = $site->fresh();
    expect($site->published)->not->toBeNull()
        ->and($site->paid_until->toDateString())->toBe(now()->addMonthsNoOverflow(6)->toDateString());
    Notification::assertSentToTimes($user, RezlifyEmail::class, 1);
    Notification::assertSentTo($user, RezlifyEmail::class, fn ($n) => $n->kind === 'site_publish_receipt');

    $this->getJson('/api/me/site/publishing')->assertOk()->assertJsonPath('data.sites.0.state', 'live');
});

it('does not put a website live when Paystack received less than the price', function () {
    spUser();
    $site = spSite('underpaid');
    spFakePaystack('success', 500000);
    $reference = spPay([$site->id]);

    $this->postJson("/api/me/site/publish-payments/$reference/check")->assertOk()->assertJsonPath('data.status', 'pending');
    expect($site->fresh()->published)->toBeNull()->and($site->fresh()->paid_until)->toBeNull();
});

it('does not put a website live while Paystack says the payment failed', function () {
    spUser();
    $site = spSite('failedpay');
    spFakePaystack('failed');
    $reference = spPay([$site->id]);

    $this->postJson("/api/me/site/publish-payments/$reference/check")->assertOk()->assertJsonPath('data.status', 'pending');
    expect($site->fresh()->published)->toBeNull();
});

it('lets the owner keep publishing edits while the time lasts', function () {
    spUser();
    $site = spSite('editsok');
    spFakePaystack();
    $this->postJson("/api/me/site/publish-payments/".spPay([$site->id])."/check")->assertOk();

    $this->postJson('/api/me/site/publish')->assertOk();
});

it('adds the months on to the end when renewing early', function () {
    spUser();
    $site = spSite('renewearly');
    spFakePaystack();
    $this->postJson("/api/me/site/publish-payments/".spPay([$site->id])."/check")->assertOk();
    $first = $site->fresh()->paid_until->copy();

    $this->postJson("/api/me/site/publish-payments/".spPay([$site->id])."/check")->assertOk();
    expect($site->fresh()->paid_until->toDateString())->toBe($first->addMonthsNoOverflow(6)->toDateString());
});

it('will not take a payment for someone else\'s website, or show someone else\'s payment', function () {
    $owner = spUser();
    $site = spSite('notyours');
    spFakePaystack();
    $reference = spPay([$site->id]);

    spUser();
    $this->postJson('/api/me/site/publish-payments', ['site_ids' => [$site->id]])->assertUnprocessable();
    $this->postJson("/api/me/site/publish-payments/$reference/check")->assertNotFound();
});

it('has nothing to pay for a free account', function () {
    spUser(true);
    $site = spSite('freepay');

    $this->postJson('/api/me/site/publish-payments', ['site_ids' => [$site->id]])->assertUnprocessable();
    $this->getJson('/api/me/site/publishing')->assertOk()->assertJsonPath('data.free', true)->assertJsonPath('data.limit', 100);
});

it('lets an ordinary account have up to a hundred websites and so can a free one', function () {
    spUser();
    $this->getJson('/api/me/sites')->assertOk()->assertJsonPath('data.limit', 100)->assertJsonPath('data.can_create', true);

    spUser(true);
    $this->getJson('/api/me/sites')->assertOk()->assertJsonPath('data.limit', 100);
});

it('switches a website off after its time and the grace days, shows a paused answer, and brings it back when paid', function () {
    Notification::fake();
    $user = spUser();
    $site = spSite('runsout');
    spFakePaystack();
    $this->postJson("/api/me/site/publish-payments/".spPay([$site->id])."/check")->assertOk();
    $this->getJson('/api/sites/runsout')->assertOk();

    // Time is up but the grace days are not: still online.
    $site->forceFill(['paid_until' => now()->subDay()->toDateString()])->save();
    $this->artisan('sitepublishing:run')->assertSuccessful();
    expect($site->fresh()->suspended_at)->toBeNull();
    $this->getJson('/api/sites/runsout')->assertOk();
    $this->getJson('/api/me/site/publishing')->assertOk()->assertJsonPath('data.sites.0.state', 'grace');

    // Past the grace days: offline.
    $site->forceFill(['paid_until' => now()->subDays(6)->toDateString()])->save();
    $this->artisan('sitepublishing:run')->assertSuccessful();
    expect($site->fresh()->suspended_reason)->toBe('expired');
    $this->getJson('/api/sites/runsout')->assertStatus(410)->assertJsonPath('paused', true);
    $this->getJson('/api/me/site/publishing')->assertOk()->assertJsonPath('data.sites.0.state', 'paused');
    $this->postJson('/api/me/site/publish')->assertStatus(402);

    // Paying brings it back.
    $this->postJson("/api/me/site/publish-payments/".spPay([$site->id])."/check")->assertOk();
    expect($site->fresh()->suspended_at)->toBeNull()->and($site->fresh()->suspended_reason)->toBeNull();
    $this->getJson('/api/sites/runsout')->assertOk();
});

it('never switches off a website we switched off ourselves when it is paid for', function () {
    $user = spUser();
    $site = spSite('oursoff');
    spFakePaystack();
    $this->postJson("/api/me/site/publish-payments/".spPay([$site->id])."/check")->assertOk();
    $site->forceFill(['suspended_at' => now(), 'suspended_reason' => null])->save();

    $this->postJson("/api/me/site/publish-payments/".spPay([$site->id])."/check")->assertOk();
    expect($site->fresh()->suspended_at)->not->toBeNull();
    $this->postJson('/api/me/site/publish')->assertStatus(403);
});

it('leaves websites of free accounts alone', function () {
    spUser(true);
    $site = spSite('teamstays');
    $this->postJson('/api/me/site/publish')->assertOk();
    $site->forceFill(['paid_until' => now()->subDays(30)->toDateString()])->save();

    $this->artisan('sitepublishing:run')->assertSuccessful();
    expect($site->fresh()->suspended_at)->toBeNull();
    $this->getJson('/api/sites/teamstays')->assertOk();
});

it('reminds the owner 7 days before, once, and again when the time is up and when it goes offline', function () {
    Notification::fake();
    $user = spUser();
    $site = spSite('remindme');
    spFakePaystack();
    $this->postJson("/api/me/site/publish-payments/".spPay([$site->id])."/check")->assertOk();
    Notification::assertSentToTimes($user, RezlifyEmail::class, 1);

    $site->forceFill(['paid_until' => now()->addDays(5)->toDateString()])->save();
    $this->artisan('sitepublishing:run')->assertSuccessful();
    $this->artisan('sitepublishing:run')->assertSuccessful();
    Notification::assertSentToTimes($user, RezlifyEmail::class, 2);
    Notification::assertSentTo($user, RezlifyEmail::class, fn ($n) => $n->kind === 'site_publish_reminder_7');

    $site->forceFill(['paid_until' => now()->subDay()->toDateString()])->save();
    $this->artisan('sitepublishing:run')->assertSuccessful();
    Notification::assertSentTo($user, RezlifyEmail::class, fn ($n) => $n->kind === 'site_publish_reminder_due');

    $site->forceFill(['paid_until' => now()->subDays(6)->toDateString()])->save();
    $this->artisan('sitepublishing:run')->assertSuccessful();
    Notification::assertSentTo($user, RezlifyEmail::class, fn ($n) => $n->kind === 'site_publish_reminder_paused');
});

it('accepts the Paystack notice with a good signature, and ignores one without', function () {
    config(['services.paystack.secret_key' => 'sk_test_publish']);
    $user = spUser();
    $site = spSite('webhookpay');
    spFakePaystack();
    $reference = spPay([$site->id]);

    $body = json_encode(['event' => 'charge.success', 'data' => ['reference' => $reference]]);
    $this->call('POST', '/api/webhooks/paystack', [], [], [], ['HTTP_X_PAYSTACK_SIGNATURE' => 'wrong', 'CONTENT_TYPE' => 'application/json'], $body)->assertStatus(401);
    expect($site->fresh()->published)->toBeNull();

    $signature = hash_hmac('sha512', $body, 'sk_test_publish');
    $this->call('POST', '/api/webhooks/paystack', [], [], [], ['HTTP_X_PAYSTACK_SIGNATURE' => $signature, 'CONTENT_TYPE' => 'application/json'], $body)->assertOk();
    expect($site->fresh()->published)->not->toBeNull();
});

it('works as before while paying to publish is switched off', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user);
    spSite('stillfree');

    $this->postJson('/api/me/site/publish')->assertOk();
    $this->getJson('/api/me/sites')->assertOk()->assertJsonPath('data.limit', 100);
    $this->getJson('/api/me/site/publishing')->assertOk()->assertJsonPath('data.charging', false)->assertJsonPath('data.free', true);
    $this->postJson('/api/me/site/publish-payments', ['site_ids' => [Site::firstWhere('name', 'stillfree')->id]])->assertUnprocessable();

    Site::firstWhere('name', 'stillfree')->forceFill(['paid_until' => now()->subDays(60)->toDateString()])->save();
    $this->artisan('sitepublishing:run')->assertSuccessful();
    expect(Site::firstWhere('name', 'stillfree')->suspended_at)->toBeNull();
});
