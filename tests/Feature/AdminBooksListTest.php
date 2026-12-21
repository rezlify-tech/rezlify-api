<?php

use App\Http\Controllers\Api\Admin\AdminBooksController;
use App\Models\SermonBook;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

uses(RefreshDatabase::class);

function abkList(array $query = []): array
{
    return (new AdminBooksController)->index(Request::create('/api/admin/books', 'GET', $query))->getData(true);
}

function abkBook(User $u, string $title, bool $published, array $extra = []): SermonBook
{
    $b = new SermonBook;
    $b->forceFill([
        'user_id' => $u->id,
        'title' => $title,
        'chapters' => [['id' => 'a', 'title' => 'One', 'body' => 'Grace is a gift we do not earn.']],
        'paid_at' => $published ? now() : null,
    ] + $extra)->save();

    return $b;
}

it('lists published and unpublished books and filters them', function () {
    $u = User::factory()->create(['name' => 'Pastor Ade']);
    abkBook($u, 'Walking in Grace', true, ['share_on' => true, 'share_token' => 'tok123', 'sale_price' => 2500]);
    abkBook($u, 'Draft About Faith', false);

    $all = abkList();
    expect($all['data'])->toHaveCount(2)
        ->and($all['meta']['counts'])->toBe(['all' => 2, 'published' => 1, 'unpublished' => 1]);

    $pub = abkList(['status' => 'published']);
    expect($pub['data'])->toHaveCount(1)
        ->and($pub['data'][0]['title'])->toBe('Walking in Grace')
        ->and($pub['data'][0]['for_sale'])->toBeTrue()
        ->and($pub['data'][0]['price'])->toBe(2500)
        ->and($pub['data'][0]['owner']['name'])->toBe('Pastor Ade');

    $draft = abkList(['status' => 'unpublished']);
    expect($draft['data'])->toHaveCount(1)->and($draft['data'][0]['published'])->toBeFalse()
        ->and($draft['data'][0]['share_token'])->toBeNull();
});

it('searches by title, author name and email', function () {
    $u = User::factory()->create(['name' => 'Pastor Ade', 'email' => 'ade@example.com']);
    $v = User::factory()->create(['name' => 'Someone Else', 'email' => 'other@mail.test']);
    abkBook($u, 'Walking in Grace', false);
    abkBook($v, 'Other Book', false);

    expect(abkList(['q' => 'grace'])['data'])->toHaveCount(1)
        ->and(abkList(['q' => 'ade@example'])['data'])->toHaveCount(1)
        ->and(abkList(['q' => 'Someone'])['data'])->toHaveCount(1)
        ->and(abkList(['q' => 'nothing-here'])['data'])->toHaveCount(0);
});

it('opens one book with its chapters, published or not', function () {
    $u = User::factory()->create();
    $b = abkBook($u, 'Draft About Faith', false);

    $out = (new AdminBooksController)->show((string) $b->id)->getData(true)['data'];
    expect($out['title'])->toBe('Draft About Faith')
        ->and($out['published'])->toBeFalse()
        ->and($out['chapters'][0]['body'])->toBe('Grace is a gift we do not earn.')
        ->and($out['words'])->toBeGreaterThan(0);
});
