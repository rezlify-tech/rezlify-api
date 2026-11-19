<?php

use App\Models\LedgerEntry;
use App\Models\StaffRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('counts this period against the one before, day by day', function () {
    $this->travelTo(now('Africa/Lagos')->setTime(15, 0));
    $super = User::factory()->create(['role' => 'admin'])->fresh();

    // Two accounts 10 days ago (the week before), three today.
    $this->travel(-10)->days();
    User::factory()->count(2)->create();
    $this->travel(10)->days();
    User::factory()->count(3)->create();
    LedgerEntry::create(['account' => 'platform_fees', 'direction' => 'credit', 'amount' => 150_000, 'description' => 'Rezlify fee']);

    Sanctum::actingAs($super);
    $res = $this->getJson('/api/admin/stats?period=week')->assertOk();
    $m = collect($res->json('data.metrics'))->keyBy('key');

    expect($m['signups']['value'])->toBe(4)        // 3 today + the super admin
        ->and($m['signups']['previous'])->toBe(2)
        ->and($m['signups']['series'])->toHaveCount(30)
        ->and(collect($m['signups']['series'])->last()['value'])->toBe(4)
        ->and($m['income']['value'])->toBe(1500)    // naira
        ->and($m['income']['unit'])->toBe('naira');

    $this->getJson('/api/admin/stats?period=today')->assertOk();
});

it('shows each role only its own numbers', function () {
    $content = User::factory()->create()->fresh();
    $content->forceFill(['staff_role_id' => StaffRole::idFor('content-moderator')])->save();

    Sanctum::actingAs($content->fresh());
    $keys = collect($this->getJson('/api/admin/stats')->json('data.metrics'))->pluck('key')->all();
    expect($keys)->toContain('ads', 'signups')
        ->not->toContain('income', 'ordersValue', 'bookingsValue');
    $now = collect($this->getJson('/api/admin/stats')->json('data.now'))->pluck('key')->all();
    expect($now)->toContain('liveAds')->not->toContain('held');
});
