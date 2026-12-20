<?php

use App\Models\BookSale;
use App\Models\BookSalePayout;
use App\Models\Site;
use App\Models\SiteOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function egrSale(User $author, string $ref, string $status, int $amount, $release, $refunded = null): BookSale
{
    // The test books table is empty; let the sale point at a book that is not there.
    if (DB::getDriverName() === 'sqlite') {
        DB::statement('PRAGMA defer_foreign_keys = ON');
    }

    return BookSale::query()->forceCreate([
        'sermon_book_id' => 999, 'user_id' => $author->id, 'buyer_email' => 'reader@example.com', 'reference' => $ref,
        'amount' => $amount, 'status' => $status, 'author_amount' => $amount, 'release_at' => $release, 'refunded_at' => $refunded,
        'paid_at' => $status === BookSale::PAID ? now()->subDay() : null,
    ]);
}

it('needs a signed-in person', function () {
    $this->getJson('/api/me/earnings')->assertUnauthorized();
});

it('works for someone with no website and nothing sold yet', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->getJson('/api/me/earnings')->assertOk()
        ->assertJsonPath('data.waiting', 0)
        ->assertJsonPath('data.on_its_way', 0)
        ->assertJsonPath('data.paid_out', 0)
        ->assertJsonPath('data.has_bank_account', false)
        ->assertJsonPath('data.has_website', false)
        ->assertJsonPath('data.books.sold', 0)
        ->assertJsonCount(0, 'data.recent');
});

it('adds website orders and book sales together and counts only what is really owed', function () {
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'lens', 'mode' => 'light', 'title' => 'Egr', 'name' => 'egrsite']);
    $site->user_id = $user->id;
    $site->save();
    $site->orders()->forceCreate([
        'code' => 'EGRAAA', 'customer_name' => 'Ada', 'phone' => '08012345678', 'delivery_method' => 'pickup',
        'subtotal' => 1_000_000, 'status' => SiteOrder::NEW, 'payment_status' => SiteOrder::PAID, 'owner_amount' => 1_000_000, 'amount_paid' => 1_000_000,
    ]);

    egrSale($user, 'egr-wait', BookSale::PAID, 300_000, now()->addDay());
    egrSale($user, 'egr-due', BookSale::PAID, 500_000, now()->subHour());
    $done = egrSale($user, 'egr-done', BookSale::PAID, 400_000, now()->subHour());
    BookSalePayout::query()->forceCreate(['book_sale_id' => $done->id, 'user_id' => $user->id, 'amount' => 400_000, 'status' => BookSalePayout::SUCCESSFUL, 'sent_at' => now()]);
    egrSale($user, 'egr-refunded', BookSale::PAID, 700_000, now()->subHour(), now());
    egrSale($user, 'egr-unpaid', BookSale::PENDING, 900_000, null);
    egrSale(User::factory()->create(), 'egr-other', BookSale::PAID, 5_000_000, now()->subHour());

    Sanctum::actingAs($user);

    $this->getJson('/api/me/earnings')->assertOk()
        ->assertJsonPath('data.has_website', true)
        ->assertJsonPath('data.website.waiting', 1_000_000)
        ->assertJsonPath('data.books.waiting', 300_000)
        ->assertJsonPath('data.books.on_its_way', 500_000)
        ->assertJsonPath('data.books.paid_out', 400_000)
        ->assertJsonPath('data.books.sold', 3)
        ->assertJsonPath('data.waiting', 1_300_000)
        ->assertJsonPath('data.on_its_way', 500_000)
        ->assertJsonPath('data.paid_out', 400_000)
        ->assertJsonCount(1, 'data.recent')
        ->assertJsonPath('data.recent.0.source', 'book');
});
