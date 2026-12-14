<?php

use App\Http\Controllers\Api\Admin\StatsController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

uses(RefreshDatabase::class);

function msStats(bool $allowed, string $period = 'month'): array
{
    $user = Mockery::mock(User::class)->makePartial();
    $user->shouldReceive('hasPermission')->andReturn($allowed);
    $request = Request::create('/api/admin/stats', 'GET', ['period' => $period]);
    $request->setUserResolver(fn () => $user);

    return (new StatsController)($request)->getData(true)['data'];
}

it('shows the money numbers to staff who can see money', function () {
    $data = msStats(true);
    $keys = collect($data['metrics'])->pluck('key');

    expect($keys)->toContain('earned', 'bookPublishing', 'bookSales', 'bookSaleFees', 'websitePublishing', 'galleryPacks')
        ->and(collect($data['now'])->pluck('key'))->toContain('earnedAll');

    $book = collect($data['metrics'])->firstWhere('key', 'bookPublishing');
    expect($book['unit'])->toBe('naira')->and($book['value'])->toBe(0)->and($book['series'])->toHaveCount(30);
});

it('hides the money numbers from staff who cannot see money', function () {
    $data = msStats(false);

    expect(collect($data['metrics'])->pluck('key')->all())->not->toContain('earned', 'bookPublishing', 'websitePublishing')
        ->and(collect($data['now'])->pluck('key')->all())->not->toContain('earnedAll');
});
