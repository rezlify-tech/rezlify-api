<?php

use App\Models\SermonBook;
use App\Models\SermonBookPurchase;
use App\Models\User;
use App\Support\BookPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    config(['services.paystack.secret_key' => 'sk_test_books', 'services.paystack.base_url' => 'https://api.paystack.co']);
    $this->owner = User::factory()->create();
    Sanctum::actingAs($this->owner);
    BookPdf::$runner = null;
});

afterEach(function () {
    BookPdf::$runner = null;
});

function bpFakePaystack(string $status = 'success', int $amount = 100000, string $currency = 'NGN'): void
{
    Http::fake([
        '*/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/book123', 'reference' => 'x']]),
        '*/transaction/verify/*' => Http::response(['status' => true, 'data' => ['status' => $status, 'amount' => $amount, 'currency' => $currency, 'fees' => 1500]]),
    ]);
}

function bpBook($t, bool $withText = true): int
{
    $id = $t->postJson('/api/me/books', ['title' => 'Walking in Grace'])->assertCreated()->json('data.id');
    if ($withText) {
        $t->patchJson("/api/me/books/{$id}", ['chapters' => [['id' => 'a', 'title' => 'One', 'body' => 'Some words here.']]])->assertOk();
    }

    return $id;
}

function bpStart($t, int $id): string
{
    return $t->postJson("/api/me/books/{$id}/publish")->assertCreated()->json('data.reference');
}

it('tells the app the price', function () {
    $id = bpBook($this);

    expect($this->getJson("/api/me/books/{$id}")->json('data.price'))->toBe(1000)
        ->and($this->getJson("/api/me/books/{$id}")->json('data.paid'))->toBeFalse();
});

it('starts a payment of 1,000 naira and records it as waiting', function () {
    bpFakePaystack();
    $id = bpBook($this);

    $res = $this->postJson("/api/me/books/{$id}/publish")->assertCreated();

    expect($res->json('data.url'))->toBe('https://checkout.paystack.com/book123')
        ->and($res->json('data.reference'))->toMatch('/^BK-[A-Z0-9]{12}$/');
    $p = SermonBookPurchase::firstOrFail();
    expect($p->amount)->toBe(100000)->and($p->status)->toBe('pending')->and($p->sermon_book_id)->toBe($id);
    Http::assertSent(fn ($r) => str_contains($r->url(), '/transaction/initialize') && $r['amount'] === 100000 && str_contains($r['callback_url'], "/account/website/books/{$id}?paid=BK-"));
});

it('will not start a payment for an empty book, a published book, or when payments are off', function () {
    bpFakePaystack();
    $empty = bpBook($this, withText: false);
    $this->postJson("/api/me/books/{$empty}/publish")->assertStatus(422);

    $id = bpBook($this);
    config(['services.paystack.secret_key' => '']);
    $this->postJson("/api/me/books/{$id}/publish")->assertStatus(503);

    config(['services.paystack.secret_key' => 'sk_test_books']);
    $book = SermonBook::findOrFail($id);
    $book->paid_at = now();
    $book->save();
    $this->postJson("/api/me/books/{$id}/publish")->assertStatus(422)->assertJsonPath('message', 'This book is already published.');
    expect(SermonBookPurchase::count())->toBe(0);
});

it('publishes the book once Paystack confirms the money, and only once', function () {
    bpFakePaystack();
    $id = bpBook($this);
    $ref = bpStart($this, $id);

    $res = $this->postJson("/api/me/books/payments/{$ref}/check")->assertOk();
    expect($res->json('data.paid'))->toBeTrue()->and($res->json('data.book.paid'))->toBeTrue();
    $first = SermonBook::findOrFail($id)->paid_at;

    $this->travel(10)->minutes();
    $this->postJson("/api/me/books/payments/{$ref}/check")->assertOk();
    expect(SermonBook::findOrFail($id)->paid_at->equalTo($first))->toBeTrue()
        ->and(SermonBookPurchase::firstOrFail()->fees)->toBe(1500);
});

it('does not publish for a payment that failed, was too small, or was in another currency', function () {
    foreach ([['failed', 100000, 'NGN'], ['abandoned', 100000, 'NGN'], ['success', 50000, 'NGN'], ['success', 100000, 'USD']] as [$status, $amount, $cur]) {
        Http::preventStrayRequests();
        bpFakePaystack($status, $amount, $cur);
        $id = bpBook($this);
        $ref = bpStart($this, $id);

        $res = $this->postJson("/api/me/books/payments/{$ref}/check")->assertOk();
        expect($res->json('data.paid'))->toBeFalse()->and(SermonBook::findOrFail($id)->paid_at)->toBeNull();
    }
});

it('keeps one person from checking another\'s payment', function () {
    bpFakePaystack();
    $ref = bpStart($this, bpBook($this));
    Sanctum::actingAs(User::factory()->create());

    $this->postJson("/api/me/books/payments/{$ref}/check")->assertNotFound();
});

it('publishes when Paystack\'s notice arrives, if the signature is right', function () {
    bpFakePaystack();
    $id = bpBook($this);
    $ref = bpStart($this, $id);
    $body = json_encode(['event' => 'charge.success', 'data' => ['reference' => $ref]]);

    $this->call('POST', '/api/webhooks/paystack', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => 'wrong'], $body)->assertStatus(401);
    expect(SermonBook::findOrFail($id)->paid_at)->toBeNull();

    $sig = hash_hmac('sha512', $body, 'sk_test_books');
    $this->call('POST', '/api/webhooks/paystack', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => $sig], $body)->assertOk();
    expect(SermonBook::findOrFail($id)->paid_at)->not->toBeNull();
});

it('unlocks the PDF only after payment', function () {
    bpFakePaystack();
    $id = bpBook($this);
    $this->getJson("/api/me/books/{$id}/pdf")->assertStatus(402);

    BookPdf::$runner = function (array $cmd, string $dir) {
        file_put_contents("{$dir}/book.pdf", '%PDF-1.7 fake');

        return [0, ''];
    };
    $this->postJson('/api/me/books/payments/'.bpStart($this, $id).'/check')->assertOk();
    $this->get("/api/me/books/{$id}/pdf")->assertOk();
});
