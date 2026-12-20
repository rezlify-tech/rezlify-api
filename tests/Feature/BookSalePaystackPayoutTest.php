<?php

use App\Models\BookSale;
use App\Models\BookSalePayout;
use App\Models\PayoutAccount;
use App\Models\SermonBook;
use App\Models\User;
use App\Services\Payments\BookSalePayouts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function pgDue(): array
{
    $author = User::factory()->create();
    Sanctum::actingAs($author);
    $id = test()->postJson('/api/me/books', ['title' => 'Grace'])->assertCreated()->json('data.id');

    $account = new PayoutAccount(['user_id' => $author->id, 'bank_code' => '058', 'bank_name' => 'GTBank', 'account_number' => '0123456789', 'account_name' => 'Test Author', 'is_default' => true]);
    $account->forceFill(['verified_at' => now()])->save();

    $sale = BookSale::query()->forceCreate([
        'sermon_book_id' => SermonBook::findOrFail($id)->id, 'user_id' => $author->id, 'buyer_email' => 'reader@example.com', 'reference' => 'PG-TEST1',
        'amount' => 300_000, 'status' => BookSale::PAID, 'author_amount' => 300_000, 'paid_at' => now()->subDays(2), 'release_at' => now()->subHour(),
    ]);

    return [$author, $sale];
}

function pgPaystack(string $transferStatus): void
{
    config(['rezlify.payments.site_payouts' => 'paystack', 'services.paystack.base_url' => 'https://api.paystack.co', 'services.paystack.secret_key' => 'sk_test_x']);
    Http::fake([
        'https://api.paystack.co/transferrecipient' => Http::response(['status' => true, 'data' => ['recipient_code' => 'RCP_test']]),
        'https://api.paystack.co/transfer' => Http::response(['status' => true, 'message' => 'ok', 'data' => ['status' => $transferStatus]]),
        'https://api.paystack.co/transfer/verify/*' => Http::response(['status' => true, 'data' => ['status' => 'success']]),
    ]);
}

it('pays an author through Paystack Transfers when that switch is on', function () {
    [, $sale] = pgDue();
    pgPaystack('success');

    expect(app(BookSalePayouts::class)->releaseDue())->toBe(1);

    $payout = BookSalePayout::query()->where('book_sale_id', $sale->id)->firstOrFail();
    expect($payout->status)->toBe(BookSalePayout::SUCCESSFUL)->and((int) $payout->amount)->toBe(300_000);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/transfer') && $r['amount'] === 300_000 && $r['recipient'] === 'RCP_test');
});

it('keeps a transfer Paystack is still working on, and finishes it later', function () {
    [, $sale] = pgDue();
    pgPaystack('pending');

    app(BookSalePayouts::class)->releaseDue();
    $payout = BookSalePayout::query()->where('book_sale_id', $sale->id)->firstOrFail();
    expect($payout->status)->toBe(BookSalePayout::PROCESSING);

    $this->travel(5)->minutes();
    app(BookSalePayouts::class)->releaseDue();

    expect($payout->fresh()->status)->toBe(BookSalePayout::SUCCESSFUL);
});

it('does not call Paystack when the switch is off', function () {
    pgDue();
    config(['rezlify.payments.site_payouts' => 'provider']);
    Http::fake();

    app(BookSalePayouts::class)->releaseDue();

    Http::assertNothingSent();
});
