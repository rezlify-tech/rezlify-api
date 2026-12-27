<?php

use App\Models\PageView;
use App\Models\User;
use App\Support\AnalyticsReport;
use App\Support\PageViews;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Midday in Lagos: these tests count by day, so a run near midnight mustn't change them.
    $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00', 'Africa/Lagos')->utc());
});

function pvRow(array $o = []): void
{
    PageView::query()->create($o + [
        'viewed_at' => now(),
        'host' => 'main',
        'path' => '/',
        'section' => 'Home',
        'visitor_id' => 'aaaaaaaa11111111',
        'user_id' => null,
        'referrer' => null,
        'device' => 'mobile',
        'country' => 'NG',
    ]);
}

it('records a visit without any ids in the address', function () {
    $this->postJson('/api/track', [
        'host' => 'studio', 'path' => '/account/website/books/12345?tab=cover', 'visitor' => 'abcdef0123456789',
        'referrer' => 'https://www.google.com/search?q=x', 'width' => 390, 'country' => 'ng',
    ])->assertNoContent();

    $v = PageView::query()->firstOrFail();
    expect($v->path)->toBe('/account/website/books/:id')
        ->and($v->section)->toBe('Books')
        ->and($v->host)->toBe('studio')
        ->and($v->referrer)->toBe('google.com')
        ->and($v->device)->toBe('mobile')
        ->and($v->country)->toBe('NG')
        ->and($v->user_id)->toBeNull();
});

it('knows who is signed in', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $this->postJson('/api/track', ['host' => 'main', 'path' => '/', 'visitor' => 'abcdef0123456780'])->assertNoContent();

    expect(PageView::query()->firstOrFail()->user_id)->toBe((string) $user->getKey());
});

it('does not record api or asset paths, and refuses an unknown site', function () {
    $this->postJson('/api/track', ['host' => 'main', 'path' => '/api/me/books', 'visitor' => 'abcdef0123456781'])->assertNoContent();
    $this->postJson('/api/track', ['host' => 'main', 'path' => '/_next/static/x.js', 'visitor' => 'abcdef0123456781'])->assertNoContent();
    expect(PageView::query()->count())->toBe(0);

    $this->postJson('/api/track', ['host' => 'someone-elses-site', 'path' => '/', 'visitor' => 'abcdef0123456781'])->assertStatus(422);
    $this->postJson('/api/track', ['host' => 'main', 'path' => '/', 'visitor' => 'NOT A VISITOR'])->assertStatus(422);
});

it('stops one browser that sends far too many visits', function () {
    for ($i = 0; $i < 70; $i++) {
        $this->postJson('/api/track', ['host' => 'main', 'path' => '/search', 'visitor' => 'abcdef0123456782']);
    }

    expect(PageView::query()->count())->toBe(60);
});

it('cleans up addresses, sections, devices and referrers', function () {
    expect(PageViews::normalise('/Read/ab12cd34ef56?x=1'))->toBe('/read/:id')
        ->and(PageViews::normalise('/earnings'))->toBe('/earnings')
        ->and(PageViews::section('studio', '/'))->toBe('Studio home')
        ->and(PageViews::section('studio', '/account/website/galleries'))->toBe('Galleries')
        ->and(PageViews::section('studio', '/verify-email'))->toBe('Sign in')
        ->and(PageViews::section('main', '/read/:id'))->toBe('Book reader')
        ->and(PageViews::section('main', '/'))->toBe('Home')
        ->and(PageViews::device(900))->toBe('tablet')
        ->and(PageViews::referrerHost('https://studio.rezlify.com/x'))->toBeNull()
        ->and(PageViews::referrerHost('https://www.facebook.com/l'))->toBe('facebook.com');
});

it('adds up visitors and what they used for the admin', function () {
    $now = CarbonImmutable::now('Africa/Lagos')->addMinute();
    pvRow(['visitor_id' => 'v000000000000001', 'host' => 'studio', 'path' => '/earnings', 'section' => 'Earnings', 'user_id' => 'U1']);
    pvRow(['visitor_id' => 'v000000000000001', 'host' => 'studio', 'path' => '/earnings', 'section' => 'Earnings', 'user_id' => 'U1']);
    pvRow(['visitor_id' => 'v000000000000002', 'host' => 'studio', 'path' => '/', 'section' => 'Studio home', 'referrer' => 'facebook.com']);
    pvRow(['visitor_id' => 'v000000000000003', 'host' => 'main', 'path' => '/search', 'section' => 'Search', 'device' => 'desktop']);
    pvRow(['visitor_id' => 'v000000000000004', 'viewed_at' => $now->subDays(10)->utc()]);

    $r = AnalyticsReport::build('week', $now);

    expect($r['current'])->toBe(['views' => 4, 'visitors' => 3, 'signedIn' => 1])
        ->and($r['previous']['visitors'])->toBe(1)
        ->and($r['live'])->toBe(3)
        ->and($r['studioFeatures'][0]['name'])->toBe('Earnings')
        ->and($r['studioFeatures'][0])->toMatchArray(['views' => 2, 'visitors' => 1])
        ->and(collect($r['referrers'])->pluck('name')->all())->toContain('facebook.com')
        ->and($r['series'])->toHaveCount(30)
        ->and(collect($r['devices'])->pluck('name')->all())->toContain('desktop');

    expect(AnalyticsReport::build('today', $now)['current']['visitors'])->toBe(3);
});
