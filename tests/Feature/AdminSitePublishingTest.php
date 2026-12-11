<?php

use App\Models\Setting;
use App\Models\Site;
use App\Models\SitePublishPayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function aspSite(string $name, array $state, bool $free = false): Site
{
    $owner = User::factory()->create();
    if ($free) {
        $owner->forceFill(['publishing_free' => true])->save();
    }
    Sanctum::actingAs($owner);
    test()->postJson('/api/me/site', ['template_key' => 'anchor', 'title' => ucfirst($name), 'name' => $name])->assertCreated();
    $site = Site::firstWhere('name', $name);
    $site->forceFill($state)->save();

    return $site;
}

function aspStaff(): void
{
    Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
}

function aspWorld(): void
{
    Setting::set('paid_publishing', 'on');
    $live = ['published_at' => now(), 'published' => ['title' => 'x']];
    aspSite('livesite', $live + ['paid_until' => now()->addDays(90)->toDateString()]);
    aspSite('endingsite', $live + ['paid_until' => now()->addDays(5)->toDateString()]);
    aspSite('gracesite', $live + ['paid_until' => now()->subDay()->toDateString()]);
    aspSite('unpaidsite', $live);
    aspSite('pausedsite', $live + ['paid_until' => now()->subDays(10)->toDateString(), 'suspended_at' => now(), 'suspended_reason' => 'expired']);
    aspSite('teamsite', $live, free: true);
}

it('lists the websites of paying accounts with how many are in each state, and leaves out the team', function () {
    aspWorld();
    aspStaff();

    $r = $this->getJson('/api/admin/website-publishing')->assertOk();
    expect(collect($r->json('data'))->pluck('name')->sort()->values()->all())->toBe(['endingsite', 'gracesite', 'livesite', 'pausedsite', 'unpaidsite']);
    foreach (['all' => 5, 'live' => 1, 'ending' => 1, 'grace' => 1, 'unpaid' => 1, 'paused' => 1] as $k => $n) {
        $r->assertJsonPath("meta.counts.$k", $n);
    }
    expect($r->json('meta.charging'))->toBeTrue();
});

it('narrows the list by state', function () {
    aspWorld();
    aspStaff();

    foreach (['live' => 'livesite', 'ending' => 'endingsite', 'grace' => 'gracesite', 'unpaid' => 'unpaidsite', 'paused' => 'pausedsite'] as $filter => $name) {
        $names = collect($this->getJson("/api/admin/website-publishing?filter=$filter")->assertOk()->json('data'))->pluck('name')->all();
        expect($names)->toBe([$name]);
    }
});

it('finds a website by its title or its owner', function () {
    aspWorld();
    aspStaff();

    expect($this->getJson('/api/admin/website-publishing?q=endingsite')->json('meta.total'))->toBe(1);
    expect($this->getJson('/api/admin/website-publishing?q=nobodyhasthis')->json('meta.total'))->toBe(0);
});

it('lists payments with the websites they covered and the money in', function () {
    Setting::set('paid_publishing', 'on');
    $a = aspSite('shopa', ['published_at' => now(), 'published' => ['x' => 1]]);
    $payer = $a->user;
    SitePublishPayment::create(['user_id' => $payer->id, 'site_ids' => [$a->id], 'months' => 6, 'amount' => 980000, 'fees' => 14700, 'reference' => 'PB-AAAAAAAAAAAA', 'status' => 'paid', 'paid_at' => now()]);
    SitePublishPayment::create(['user_id' => $payer->id, 'site_ids' => [$a->id], 'months' => 6, 'amount' => 980000, 'reference' => 'PB-BBBBBBBBBBBB', 'status' => 'pending']);
    aspStaff();

    $r = $this->getJson('/api/admin/website-publishing?view=payments')->assertOk();
    $r->assertJsonPath('meta.counts.all', 2)->assertJsonPath('meta.counts.paid', 1)->assertJsonPath('meta.counts.pending', 1);
    expect($r->json('meta.revenue_total'))->toBe(980000);
    expect($r->json('data.0.sites'))->toBe(['Shopa']);

    expect($this->getJson('/api/admin/website-publishing?view=payments&filter=paid')->json('data.*.reference'))->toBe(['PB-AAAAAAAAAAAA']);
    expect($this->getJson('/api/admin/website-publishing?view=payments&q=bbbb')->json('data.*.reference'))->toBe(['PB-BBBBBBBBBBBB']);
});

it('is hidden from people who are not staff', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->getJson('/api/admin/website-publishing')->assertStatus(404);
});
