<?php

use App\Models\BookSale;
use App\Models\BookSalePayout;
use App\Models\PayoutAccount;
use App\Models\SermonBook;
use App\Models\User;
use App\Services\Payments\BookSalePayouts;
use App\Services\Payments\FakePaymentProvider;
use App\Services\Payments\PaymentProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** A book written by a new author, and a sale of it for ₦3,000 that the reader has not paid for yet. */
function bsSale(User $author, string $ref = 'BS-TEST1'): BookSale
{
    Sanctum::actingAs($author);
    $id = test()->postJson('/api/me/books', ['title' => 'Grace'])->assertCreated()->json('data.id');

    return BookSale::create([
        'sermon_book_id' => SermonBook::findOrFail($id)->id,
        'user_id' => $author->id,
        'buyer_email' => 'reader@example.com',
        'reference' => $ref,
        'amount' => 300_000,
        'status' => BookSale::PENDING,
    ]);
}

function bsBank(User $author): PayoutAccount
{
    $account = new PayoutAccount(['user_id' => $author->id, 'bank_code' => '058', 'bank_name' => 'GTBank', 'account_number' => '0123456789', 'account_name' => 'Test Author', 'is_default' => true]);
    $account->forceFill(['verified_at' => now()])->save();

    return $account;
}

beforeEach(function () {
    app()->bind(PaymentProvider::class, FakePaymentProvider::class);
});

it('keeps 5% for Rezlify by default and takes Paystack\'s charge from the author', function () {
    $sale = bsSale(User::factory()->create());

    expect($sale->markPaid(300_000, 6_000))->toBeTrue();
    $sale->refresh();

    expect($sale->status)->toBe(BookSale::PAID)
        ->and($sale->rezlify_fee)->toBe(15_000)
        ->and($sale->provider_fee)->toBe(6_000)
        ->and($sale->author_amount)->toBe(279_000)
        ->and($sale->release_at)->not->toBeNull();
});

it('counts a payment once, and not when the reader paid too little', function () {
    $sale = bsSale(User::factory()->create());

    expect($sale->markPaid(100_000))->toBeFalse();
    expect($sale->fresh()->status)->toBe(BookSale::PENDING);

    expect($sale->markPaid(300_000))->toBeTrue();
    expect($sale->markPaid(300_000))->toBeFalse();
});

it('pays the author after the waiting time, once', function () {
    $author = User::factory()->create();
    bsBank($author);
    $sale = bsSale($author);
    $sale->markPaid(300_000, 0);

    expect(app(BookSalePayouts::class)->releaseDue())->toBe(0);

    $sale->update(['release_at' => now()->subMinute()]);
    expect(app(BookSalePayouts::class)->releaseDue())->toBe(1);

    $payout = $sale->fresh()->payout;
    expect($payout->status)->toBe(BookSalePayout::SUCCESSFUL)->and($payout->amount)->toBe(285_000);

    expect(app(BookSalePayouts::class)->releaseDue())->toBe(0);
});

it('holds the money when the author has no bank account yet, then pays once they add one', function () {
    $author = User::factory()->create();
    $sale = bsSale($author);
    $sale->markPaid(300_000, 0);
    $sale->update(['release_at' => now()->subMinute()]);

    app(BookSalePayouts::class)->releaseDue();
    expect($sale->fresh()->payout->status)->toBe(BookSalePayout::FAILED)
        ->and($sale->fresh()->payout->failure_reason)->toBe('No bank account on file');

    bsBank($author);
    app(BookSalePayouts::class)->releaseDue();
    expect($sale->fresh()->payout->status)->toBe(BookSalePayout::SUCCESSFUL);
});

it('does not pay a refunded sale', function () {
    $author = User::factory()->create();
    bsBank($author);
    $sale = bsSale($author);
    $sale->markPaid(300_000, 0);
    $sale->update(['release_at' => now()->subMinute(), 'refunded_at' => now()]);

    expect(app(BookSalePayouts::class)->releaseDue())->toBe(0);
});
