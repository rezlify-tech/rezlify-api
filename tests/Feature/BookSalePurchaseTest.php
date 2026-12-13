<?php

use App\Models\BookSale;
use App\Models\SermonBook;
use App\Models\User;
use App\Support\BookPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    config(['services.paystack.secret_key' => 'sk_test_sales', 'services.paystack.base_url' => 'https://api.paystack.co']);
    $this->author = User::factory()->create();
    Sanctum::actingAs($this->author);
    BookPdf::$runner = null;
});

afterEach(function () {
    BookPdf::$runner = null;
});

function bqPaystack(string $status = 'success', int $amount = 300000, string $currency = 'NGN'): void
{
    Http::fake([
        '*/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/sale123', 'reference' => 'x']]),
        '*/transaction/verify/*' => Http::response(['status' => true, 'data' => ['status' => $status, 'amount' => $amount, 'currency' => $currency, 'fees' => 6000]]),
    ]);
}

/** A published book, owned by the signed-in author. Returns its id. */
function bqBook($t, bool $published = true): int
{
    $id = $t->postJson('/api/me/books', ['title' => 'The Blueprint'])->assertCreated()->json('data.id');
    $t->patchJson("/api/me/books/{$id}", ['chapters' => [['id' => 'a', 'title' => 'One', 'body' => 'Some words here.']]])->assertOk();
    if ($published) {
        $book = SermonBook::findOrFail($id);
        $book->paid_at = now();
        $book->save();
    }

    return $id;
}

/** Puts a ₦3,000 price on the book and returns the buying token. */
function bqPriced($t, int $id): string
{
    $t->putJson("/api/me/books/{$id}/sale", ['price' => 3000])->assertOk();

    return (string) SermonBook::findOrFail($id)->share_token;
}

it('lets an author price a published book, and gives the buying link', function () {
    $id = bqBook($this);

    $res = $this->putJson("/api/me/books/{$id}/sale", ['price' => 3000])->assertOk();
    $token = SermonBook::findOrFail($id)->share_token;

    expect($token)->toMatch('/^[a-z0-9]{10}$/')
        ->and($res->json('data.price'))->toBe(3000)
        ->and($res->json('data.buy_path'))->toBe("/buy/{$token}")
        ->and($res->json('data.sold'))->toBe(0);

    $this->putJson("/api/me/books/{$id}/sale", ['price' => null])->assertOk()->assertJsonPath('data.buy_path', null);
});

it('refuses a price on a book that is not published, or a silly price', function () {
    $draft = bqBook($this, false);
    $this->putJson("/api/me/books/{$draft}/sale", ['price' => 3000])->assertStatus(402);

    $id = bqBook($this);
    $this->putJson("/api/me/books/{$id}/sale", ['price' => 50])->assertStatus(422);
    $this->putJson("/api/me/books/{$id}/sale", ['price' => 5000000])->assertStatus(422);
});

it('shows the offer only while the book has a price', function () {
    $id = bqBook($this);
    $token = bqPriced($this, $id);

    $this->getJson("/api/public/books/{$token}/sale")->assertOk()->assertJsonPath('data.price', 3000)->assertJsonPath('data.title', 'The Blueprint');

    $this->putJson("/api/me/books/{$id}/sale", ['price' => null])->assertOk();
    $this->getJson("/api/public/books/{$token}/sale")->assertNotFound();
});

it('starts a payment for the price, for a reader who is not signed in', function () {
    bqPaystack();
    $id = bqBook($this);
    $token = bqPriced($this, $id);

    $res = $this->postJson("/api/public/books/{$token}/buy", ['name' => 'Ada', 'email' => 'Ada@Example.com'])->assertCreated();

    expect($res->json('data.url'))->toBe('https://checkout.paystack.com/sale123')
        ->and($res->json('data.reference'))->toMatch('/^BS-[A-Z0-9]{12}$/');
    $sale = BookSale::firstOrFail();
    expect($sale->amount)->toBe(300000)->and($sale->status)->toBe('pending')->and($sale->buyer_email)->toBe('ada@example.com')->and($sale->user_id)->toBe($this->author->id);
    Http::assertSent(fn ($r) => str_contains($r->url(), '/transaction/initialize') && $r['amount'] === 300000 && str_contains($r['callback_url'], "/buy/{$token}?paid=BS-"));

    $this->postJson("/api/public/books/{$token}/buy", ['email' => 'not an email'])->assertStatus(422);
});

it('counts the payment once, splits it, and gives the reader a download link', function () {
    bqPaystack();
    $id = bqBook($this);
    $token = bqPriced($this, $id);
    $ref = $this->postJson("/api/public/books/{$token}/buy", ['email' => 'ada@example.com'])->json('data.reference');

    $res = $this->postJson("/api/public/book-sales/{$ref}/check")->assertOk();
    expect($res->json('data.paid'))->toBeTrue()->and($res->json('data.download_path'))->toStartWith("/api/public/book-sales/{$ref}/");

    $sale = BookSale::firstOrFail();
    expect($sale->rezlify_fee)->toBe(15000)->and($sale->provider_fee)->toBe(6000)->and($sale->author_amount)->toBe(279000);
    $first = $sale->paid_at;

    $this->travel(10)->minutes();
    $this->postJson("/api/public/book-sales/{$ref}/check")->assertOk();
    expect(BookSale::firstOrFail()->paid_at->equalTo($first))->toBeTrue();

    $mine = $this->getJson("/api/me/books/{$id}/sale")->assertOk();
    expect($mine->json('data.sold'))->toBe(1)->and($mine->json('data.earned'))->toBe(279000);
});

it('does not count a payment that failed, was too small, or was in another currency', function () {
    $id = bqBook($this);
    $token = bqPriced($this, $id);

    foreach ([['failed', 300000, 'NGN'], ['success', 100000, 'NGN'], ['success', 300000, 'USD']] as [$status, $amount, $currency]) {
        bqPaystack($status, $amount, $currency);
        $ref = $this->postJson("/api/public/books/{$token}/buy", ['email' => 'ada@example.com'])->json('data.reference');
        $res = $this->postJson("/api/public/book-sales/{$ref}/check")->assertOk();
        expect($res->json('data.paid'))->toBeFalse()->and($res->json('data.download_path'))->toBeNull();
    }
    expect(BookSale::where('status', 'paid')->count())->toBe(0);
});

it('counts the sale when Paystack\'s notice arrives, if the signature is right', function () {
    bqPaystack();
    $id = bqBook($this);
    $token = bqPriced($this, $id);
    $ref = $this->postJson("/api/public/books/{$token}/buy", ['email' => 'ada@example.com'])->json('data.reference');
    $body = json_encode(['event' => 'charge.success', 'data' => ['reference' => $ref]]);

    $this->call('POST', '/api/webhooks/paystack', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => 'wrong'], $body)->assertStatus(401);
    expect(BookSale::firstOrFail()->status)->toBe('pending');

    $sig = hash_hmac('sha512', $body, 'sk_test_sales');
    $this->call('POST', '/api/webhooks/paystack', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => $sig], $body)->assertOk();
    expect(BookSale::firstOrFail()->status)->toBe('paid');
});

it('gives the PDF only to a reader who paid, with the right secret', function () {
    bqPaystack();
    $id = bqBook($this);
    $token = bqPriced($this, $id);
    $ref = $this->postJson("/api/public/books/{$token}/buy", ['email' => 'ada@example.com'])->json('data.reference');
    $secret = BookSale::firstOrFail()->download_token;

    BookPdf::$runner = function (array $cmd, string $dir) {
        file_put_contents("{$dir}/book.pdf", '%PDF-1.7 fake');

        return [0, ''];
    };

    $this->get("/api/public/book-sales/{$ref}/{$secret}/pdf")->assertNotFound();

    $this->postJson("/api/public/book-sales/{$ref}/check")->assertOk();
    $this->get("/api/public/book-sales/{$ref}/".str_repeat('a', 32).'/pdf')->assertNotFound();
    $this->get("/api/public/book-sales/{$ref}/{$secret}/pdf")->assertOk();

    BookSale::firstOrFail()->update(['refunded_at' => now()]);
    $this->get("/api/public/book-sales/{$ref}/{$secret}/pdf")->assertNotFound();
});

it('keeps other authors from pricing or reading the sales of a book that is not theirs', function () {
    $id = bqBook($this);
    Sanctum::actingAs(User::factory()->create());

    $this->putJson("/api/me/books/{$id}/sale", ['price' => 3000])->assertNotFound();
    $this->getJson("/api/me/books/{$id}/sale")->assertNotFound();
});
