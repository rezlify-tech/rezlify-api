<?php

use App\Http\Controllers\Api\Admin\BookPaymentsController;
use App\Models\BookSale;
use App\Models\SermonBook;
use App\Models\SermonBookPurchase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function bkaList(array $query): array
{
    return (new BookPaymentsController)->index(Request::create('/api/admin/book-payments', 'GET', $query))->getData(true);
}

/** An author who has started paying to publish a book: one pending payment of the book price. */
function bkaBook($t): array
{
    Storage::fake('local');
    config(['services.paystack.secret_key' => 'sk_test_bka', 'services.paystack.base_url' => 'https://api.paystack.co']);
    Http::fake(['*/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/b', 'reference' => 'x']])]);
    $author = User::factory()->create(['name' => 'Pastor Ade']);
    Sanctum::actingAs($author);
    $id = $t->postJson('/api/me/books', ['title' => 'Walking in Grace'])->assertCreated()->json('data.id');
    $t->patchJson("/api/me/books/{$id}", ['chapters' => [['id' => 'a', 'title' => 'One', 'body' => 'Some words here.']]])->assertOk();
    $t->postJson("/api/me/books/{$id}/publish")->assertCreated();

    return [$author, SermonBook::findOrFail($id)];
}

it('lists book publishing payments and only counts the paid ones as money', function () {
    bkaBook($this);

    $out = bkaList(['view' => 'publishing']);
    expect($out['data'])->toHaveCount(1)
        ->and($out['data'][0]['book'])->toBe('Walking in Grace')
        ->and($out['data'][0]['status'])->toBe('pending')
        ->and($out['data'][0]['owner']['name'])->toBe('Pastor Ade')
        ->and($out['meta']['revenue_total'])->toBe(0)
        ->and($out['meta']['counts'])->toBe(['all' => 1, 'paid' => 0, 'pending' => 1]);

    SermonBookPurchase::query()->update(['status' => SermonBookPurchase::PAID, 'paid_at' => now()]);

    $out = bkaList(['view' => 'publishing', 'filter' => 'paid']);
    expect($out['data'])->toHaveCount(1)
        ->and($out['meta']['revenue_total'])->toBe(100000)
        ->and($out['meta']['revenue_30_days'])->toBe(100000)
        ->and(bkaList(['view' => 'publishing', 'filter' => 'pending'])['data'])->toHaveCount(0)
        ->and(bkaList(['view' => 'publishing', 'q' => 'walking'])['data'])->toHaveCount(1)
        ->and(bkaList(['view' => 'publishing', 'q' => 'nobody'])['data'])->toHaveCount(0);
});

it('lists book sales with what Rezlify earned and what authors are owed', function () {
    [$author, $book] = bkaBook($this);
    $sale = fn (array $more = []) => BookSale::create($more + [
        'sermon_book_id' => $book->id, 'user_id' => $author->id, 'buyer_name' => 'Ife', 'buyer_email' => 'ife@example.com',
        'reference' => 'BS-'.random_int(100000, 999999), 'amount' => 200000, 'status' => BookSale::PAID, 'provider_fee' => 4000,
        'rezlify_fee' => 10000, 'author_amount' => 186000, 'paid_at' => now(), 'release_at' => now()->addDay(),
    ]);
    $sale();
    $sale(['refunded_at' => now()]);
    $sale(['status' => BookSale::PENDING, 'paid_at' => null, 'release_at' => null, 'rezlify_fee' => 0, 'author_amount' => 0]);

    $out = bkaList(['view' => 'sales']);
    expect($out['data'])->toHaveCount(3)
        ->and($out['meta']['sales_total'])->toBe(200000)
        ->and($out['meta']['rezlify_fees_total'])->toBe(10000)
        ->and($out['meta']['owed_to_authors'])->toBe(186000)
        ->and($out['meta']['counts'])->toMatchArray(['all' => 3, 'paid' => 2, 'holding' => 1, 'refunded' => 1, 'pending' => 1, 'paidout' => 0])
        ->and(bkaList(['view' => 'sales', 'filter' => 'holding'])['data'])->toHaveCount(1)
        ->and(bkaList(['view' => 'sales', 'q' => 'ife@example'])['data'])->toHaveCount(3)
        ->and($out['data'][0]['book'])->toBe('Walking in Grace')
        ->and($out['data'][0]['author']['name'])->toBe('Pastor Ade');
});
