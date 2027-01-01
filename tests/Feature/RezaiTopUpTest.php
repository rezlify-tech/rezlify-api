<?php

use App\Models\AiTopUp;
use App\Models\RezaiPlan;
use App\Models\RezaiProject;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\RezlifyEmail;
use App\Services\Rezai\Credits;
use App\Services\Rezai\Projects;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['rezai.model' => 'gemini:test-model', 'rezai.keys' => ['gemini' => 'k'], 'services.paystack.secret_key' => 'sk_test_x']);
    Bus::fake();
    Notification::fake();
    Http::preventStrayRequests();
    Sanctum::actingAs($this->user = User::factory()->create());
});

/** Paystack says each payment went through (or not), paid the given way. */
function rezaiPaystack(int $naira, string $channel = 'card', string $status = 'success'): void
{
    Http::fake([
        '*/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/rez123', 'reference' => 'x']]),
        '*/transaction/charge_authorization' => Http::response(['status' => true, 'data' => ['status' => $status]]),
        '*/transaction/verify/*' => Http::response(['status' => true, 'data' => ['status' => $status, 'amount' => $naira * 100, 'currency' => 'NGN', 'fees' => 750,
            'authorization' => ['channel' => $channel, 'reusable' => $channel === 'card', 'authorization_code' => 'AUTH_abc']]]),
    ]);
}

function rezaiBuy(string $item): void
{
    $reference = test()->postJson('/api/me/rezai/top-ups', ['item' => $item])->assertCreated()->json('data.reference');
    test()->postJson("/api/me/rezai/top-ups/{$reference}/check")->assertOk()->assertJsonPath('data.paid', true);
}

it('gives free credits each day up to a monthly limit, and charges more for a new website than a change', function () {
    $this->getJson('/api/me/rezai')->assertJsonPath('data.left_today', 5)->assertJsonPath('data.costs.new', 5)->assertJsonPath('data.costs.change', 1);
    $this->postJson('/api/me/rezai', ['request' => 'A website for my salon in Akure'])->assertStatus(202)->assertJsonPath('data.left_today', 0);
    $project = RezaiProject::query()->sole();
    Projects::giveBack($project);
    Projects::giveBack($project->fresh());
    expect(Credits::freeLeft($this->user->id))->toBe(5);

    Setting::set('rezai_free_monthly', '7');
    Credits::spend($this->user->id, 5);
    $this->travel(1)->days();
    expect(Credits::freeLeft($this->user->id))->toBeLessThanOrEqual(5);
});

it('refuses without enough credits and says what is on sale', function () {
    rezaiPaystack(2000);
    Setting::set('rezai_free_daily', '2');
    $this->postJson('/api/me/rezai', ['request' => 'A website for my salon in Akure'])->assertStatus(422)
        ->assertJsonPath('top_up.packs.0.price', 2000)->assertJsonPath('top_up.plan.credits', 35)
        ->assertJsonPath('errors.request.0', 'A new website uses 5 credits and you have 2. Free credits come back later, or add more now.');

    rezaiBuy('small');
    // Two free ones and three bought ones.
    $this->postJson('/api/me/rezai', ['request' => 'A website for my salon in Akure'])->assertStatus(202)
        ->assertJsonPath('data.left_today', 0)->assertJsonPath('data.paid_left', 7);
    Projects::giveBack(RezaiProject::query()->sole());
    expect(Credits::paidLeft($this->user->id))->toBe(10)->and(Credits::freeLeft($this->user->id))->toBe(2)
        ->and(AiTopUp::query()->sole()->expires_at->gt(now()->addMonths(11)))->toBeTrue();
});

it('renews a monthly plan paid by card until it is cancelled, using plan credits before bought ones', function () {
    rezaiPaystack(5000);
    rezaiBuy('plan');
    $plan = RezaiPlan::query()->sole();
    expect($plan->renews)->toBeTrue()->and($plan->authorization)->toBe('AUTH_abc')->and($plan->getRawOriginal('authorization'))->not->toContain('AUTH_abc');
    $this->postJson('/api/me/rezai/top-ups', ['item' => 'plan'])->assertStatus(422);
    $this->getJson('/api/me/rezai')->assertJsonPath('data.plan.renews', true)->assertJsonPath('data.paid_left', 35)->assertJsonMissingPath('data.plan.authorization');

    $this->artisan('rezai:renew')->assertSuccessful();
    expect(AiTopUp::count())->toBe(1);
    $this->travelTo($plan->renews_at->copy()->addHour());
    $this->artisan('rezai:renew')->assertSuccessful();
    $this->artisan('rezai:renew')->assertSuccessful();
    // Last month's 35 carry over for one month.
    expect(AiTopUp::count())->toBe(2)->and(Credits::paidLeft($this->user->id))->toBe(70)->and($plan->fresh()->renews_at->isFuture())->toBeTrue();
    Setting::set('rezai_free_daily', '0');
    Credits::spend($this->user->id, 5);
    expect(AiTopUp::query()->orderBy('id')->first()->used)->toBe(5);

    $this->postJson('/api/me/rezai/plan/cancel')->assertOk()->assertJsonPath('data.renews', false);
    $this->travelTo($plan->fresh()->renews_at->copy()->addHour());
    $this->artisan('rezai:renew')->assertSuccessful();
    expect(AiTopUp::count())->toBe(2)->and($plan->fresh()->authorization)->toBeNull();
});

it('does not renew by itself when paid by transfer, and reminds them', function () {
    rezaiPaystack(5000, 'bank_transfer');
    rezaiBuy('plan');
    $plan = RezaiPlan::query()->sole();
    expect($plan->renews)->toBeFalse()->and($plan->authorization)->toBeNull();
    $this->travelTo($plan->renews_at->copy()->subDays(2));
    $this->artisan('rezai:renew')->assertSuccessful();
    $this->artisan('rezai:renew')->assertSuccessful();
    Notification::assertSentToTimes($this->user, RezlifyEmail::class, 1);
});

it('gives up on a card that fails three days running', function () {
    rezaiPaystack(5000);
    rezaiBuy('plan');
    $plan = RezaiPlan::query()->sole();
    Http::swap(new Illuminate\Http\Client\Factory);
    rezaiPaystack(5000, 'card', 'failed');
    $this->travelTo($plan->renews_at->copy()->addHour());
    foreach (range(1, 4) as $day) {
        $this->artisan('rezai:renew')->assertSuccessful();
        $this->travel(25)->hours();
    }
    expect($plan->fresh()->renews)->toBeFalse()->and(AiTopUp::query()->where('status', 'failed')->count())->toBe(3);
    Notification::assertSentToTimes($this->user, RezlifyEmail::class, 2);
});
