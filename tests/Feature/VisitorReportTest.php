<?php

use Carbon\CarbonImmutable;
use App\Models\PageView;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Midday in Lagos: these tests count by day, so a run near midnight mustn't change them.
    $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00', 'Africa/Lagos')->utc());
});

function vrRow(array $o = []): void
{
    PageView::query()->create($o + [
        'viewed_at' => now(), 'host' => 'main', 'path' => '/', 'section' => 'Home',
        'visitor_id' => 'aaaaaaaa11111111', 'user_id' => null, 'referrer' => null, 'device' => 'mobile', 'country' => 'NG',
    ]);
}

function vrAdmin(): User
{
    $u = User::factory()->create(['role' => 'admin']);
    Sanctum::actingAs($u);

    return $u;
}

it('lists visitors with their latest page and who they are when they signed in', function () {
    $this->travelTo(now('Africa/Lagos')->setTime(12, 0)->utc());
    vrAdmin();
    $ada = User::factory()->create(['name' => 'Ada Obi', 'email' => 'ada@example.com']);
    vrRow(['visitor_id' => 'aaaaaaaa11111111', 'host' => 'studio', 'path' => '/earnings', 'section' => 'Earnings', 'viewed_at' => now()->subMinutes(5)]);
    vrRow(['visitor_id' => 'aaaaaaaa11111111', 'host' => 'studio', 'path' => '/account/website/books', 'section' => 'Books', 'user_id' => (string) $ada->id, 'viewed_at' => now()->subMinute()]);
    vrRow(['visitor_id' => 'bbbbbbbb22222222', 'device' => 'desktop', 'country' => 'GH', 'referrer' => 'google.com']);

    $r = $this->getJson('/api/admin/analytics/visitors?period=today')->assertOk()->json('data');

    expect($r['total'])->toBe(2)->and($r['visitors'])->toHaveCount(2);
    $a = collect($r['visitors'])->firstWhere('id', 'aaaaaaaa11111111');
    expect($a['user']['name'])->toBe('Ada Obi')->and($a['views'])->toBe(2)->and($a['lastPage']['section'])->toBe('Books');
    $b = collect($r['visitors'])->firstWhere('id', 'bbbbbbbb22222222');
    expect($b['user'])->toBeNull()->and($b['country'])->toBe('GH')->and($b['referrer'])->toBe('google.com');
});

it('filters by site and signed-in, and searches by name, email or id', function () {
    vrAdmin();
    $ada = User::factory()->create(['name' => 'Ada Obi', 'email' => 'ada@example.com']);
    vrRow(['visitor_id' => 'aaaaaaaa11111111', 'host' => 'studio', 'user_id' => (string) $ada->id]);
    vrRow(['visitor_id' => 'bbbbbbbb22222222', 'host' => 'main']);

    expect($this->getJson('/api/admin/analytics/visitors?site=studio')->json('data.total'))->toBe(1)
        ->and($this->getJson('/api/admin/analytics/visitors?signed=1')->json('data.total'))->toBe(1)
        ->and($this->getJson('/api/admin/analytics/visitors?q=ADA')->json('data.visitors.0.id'))->toBe('aaaaaaaa11111111')
        ->and($this->getJson('/api/admin/analytics/visitors?q=example.com')->json('data.total'))->toBe(1)
        ->and($this->getJson('/api/admin/analytics/visitors?q=bbbb')->json('data.visitors.0.id'))->toBe('bbbbbbbb22222222')
        ->and($this->getJson('/api/admin/analytics/visitors?q=nobody')->json('data.total'))->toBe(0);
});

it('leaves out visits older than the period', function () {
    vrAdmin();
    vrRow(['visitor_id' => 'cccccccc33333333', 'viewed_at' => now()->subDays(20)]);

    expect($this->getJson('/api/admin/analytics/visitors?period=week')->json('data.total'))->toBe(0)
        ->and($this->getJson('/api/admin/analytics/visitors?period=month')->json('data.total'))->toBe(1);
});

it('shows every page one visitor opened, newest first', function () {
    vrAdmin();
    vrRow(['viewed_at' => now()->subMinutes(10), 'path' => '/', 'section' => 'Home']);
    vrRow(['viewed_at' => now()->subMinutes(2), 'path' => '/search', 'section' => 'Search']);

    $d = $this->getJson('/api/admin/analytics/visitors/aaaaaaaa11111111')->assertOk()->json('data');

    expect($d['views'])->toBe(2)->and($d['pages'][0]['section'])->toBe('Search')->and($d['pages'][1]['section'])->toBe('Home');
    $this->getJson('/api/admin/analytics/visitors/dddddddd44444444')->assertNotFound();
});

it('keeps people without the users permission out', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->getJson('/api/admin/analytics/visitors')->assertNotFound();
});
