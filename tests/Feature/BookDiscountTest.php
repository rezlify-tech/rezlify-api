<?php

use App\Models\BookDiscountCode;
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
    config(['services.paystack.secret_key' => 'sk_test_codes', 'services.paystack.base_url' => 'https://api.paystack.co']);
    $this->author = User::factory()->create();
    Sanctum::actingAs($this->author);
    BookPdf::$runner = null;
});

afterEach(function () {
    BookPdf::$runner = null;
});

function dcPaystack(int $amount = 240000): void
{
    Http::fake([
        '*/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/dc123', 'reference' => 'x']]),
        '*/transaction/verify/*' => Http::response(['status' => true, 'data' => ['status' => 'success', 'amount' => $amount, 'currency' => 'NGN', 'fees' => 4000]]),
    ]);
}

/** A published book priced at ₦3,000, owned by the signed-in author. Returns [id, token]. */
function dcBook($t, int $price = 3000): array
{
    $id = $t->postJson('/api/me/books', ['title' => 'The Blueprint'])->assertCreated()->json('data.id');
    $book = SermonBook::findOrFail($id);
    $book->paid_at = now();
    $book->save();
    $t->putJson("/api/me/books/{$id}/sale", ['price' => $price])->assertOk();

    return [$id, (string) SermonBook::findOrFail($id)->share_token];
}

function dcCode($t, int $id, array $over = []): array
{
    return $t->postJson("/api/me/books/{$id}/codes", array_merge(['code' => 'launch20', 'percent' => 20], $over))->assertCreated()->json('data');
}

it('lets an author make a code, in capitals, and list it', function () {
    [$id] = dcBook($this);

    $made = dcCode($this, $id, ['code' => ' launch 20 ']);

    expect($made['code'])->toBe('LAUNCH20')->and($made['percent'])->toBe(20)->and($made['working'])->toBeTrue();
    $this->getJson("/api/me/books/{$id}/codes")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'LAUNCH20');
});

it('refuses a repeated code, a silly percent and a past day', function () {
    [$id] = dcBook($this);
    dcCode($this, $id);

    $this->postJson("/api/me/books/{$id}/codes", ['code' => 'LAUNCH20', 'percent' => 10])->assertStatus(422);
    $this->postJson("/api/me/books/{$id}/codes", ['code' => 'FREE', 'percent' => 100])->assertStatus(422)->assertJsonValidationErrors('percent');
    $this->postJson("/api/me/books/{$id}/codes", ['code' => 'OLD', 'percent' => 10, 'ends_on' => now()->subDay()->toDateString()])->assertStatus(422);
    $this->postJson("/api/me/books/{$id}/codes", ['code' => 'no!', 'percent' => 10])->assertStatus(422)->assertJsonValidationErrors('code');
});

it('keeps an author away from another author\'s book', function () {
    [$id] = dcBook($this);
    Sanctum::actingAs(User::factory()->create());

    $this->getJson("/api/me/books/{$id}/codes")->assertNotFound();
    $this->postJson("/api/me/books/{$id}/codes", ['code' => 'STEAL', 'percent' => 10])->assertNotFound();
});

it('tells a reader what the book costs with a working code, and says no the same way to every bad one', function () {
    [$id, $token] = dcBook($this);
    dcCode($this, $id);
    dcCode($this, $id, ['code' => 'OLDONE', 'ends_on' => now()->toDateString()]);
    BookDiscountCode::where('code', 'OLDONE')->update(['ends_at' => now()->subHour()]);

    $this->postJson("/api/public/books/{$token}/code", ['code' => 'launch20'])->assertOk()
        ->assertJsonPath('data.percent', 20)->assertJsonPath('data.original', 300000)->assertJsonPath('data.off', 60000)->assertJsonPath('data.final', 240000);

    $this->postJson("/api/public/books/{$token}/code", ['code' => 'NOPE'])->assertStatus(422)->assertJsonPath('message', 'That code is not valid.');
    $this->postJson("/api/public/books/{$token}/code", ['code' => 'OLDONE'])->assertStatus(422)->assertJsonPath('message', 'That code is not valid.');
});

it('charges the discounted price, and counts the sale once it is paid', function () {
    [$id, $token] = dcBook($this);
    dcCode($this, $id);
    dcPaystack();

    $ref = $this->postJson("/api/public/books/{$token}/buy", ['email' => 'reader@example.com', 'code' => 'LAUNCH20'])->assertCreated()->json('data.reference');

    $sale = BookSale::where('reference', $ref)->firstOrFail();
    expect($sale->amount)->toBe(240000)->and($sale->discount_amount)->toBe(60000)->and($sale->discount_code_id)->not->toBeNull();
    Http::assertSent(fn ($r) => str_contains($r->url(), 'transaction/initialize') && (int) $r['amount'] === 240000);

    $this->postJson("/api/public/book-sales/{$ref}/check")->assertOk()->assertJsonPath('data.paid', true);
    expect(BookDiscountCode::first()->paidUses())->toBe(1);
    $this->getJson("/api/me/books/{$id}/codes")->assertJsonPath('data.0.used', 1);
});

it('refuses to buy with a bad code instead of quietly charging the full price', function () {
    [, $token] = dcBook($this);
    dcPaystack();

    $this->postJson("/api/public/books/{$token}/buy", ['email' => 'reader@example.com', 'code' => 'WRONG'])->assertStatus(422);
    expect(BookSale::count())->toBe(0);
});

it('charges the full price with no code', function () {
    [, $token] = dcBook($this);
    dcPaystack(300000);

    $ref = $this->postJson("/api/public/books/{$token}/buy", ['email' => 'reader@example.com'])->assertCreated()->json('data.reference');

    expect(BookSale::where('reference', $ref)->first()->amount)->toBe(300000);
});

it('stops a code when its uses run out, and when the author deletes it', function () {
    [$id, $token] = dcBook($this);
    $code = dcCode($this, $id, ['max_uses' => 1]);
    dcPaystack();

    $this->postJson("/api/public/books/{$token}/buy", ['email' => 'a@example.com', 'code' => 'LAUNCH20'])->assertCreated();
    $this->postJson("/api/public/books/{$token}/buy", ['email' => 'b@example.com', 'code' => 'LAUNCH20'])->assertStatus(422);

    $this->deleteJson("/api/me/books/{$id}/codes/{$code['id']}")->assertOk()->assertJsonCount(0, 'data');
    $this->postJson("/api/public/books/{$token}/code", ['code' => 'LAUNCH20'])->assertStatus(422);
});

it('refuses a code that would take the price under the smallest amount Paystack accepts', function () {
    [$id, $token] = dcBook($this, 100);
    dcCode($this, $id, ['percent' => 90]);

    $this->postJson("/api/public/books/{$token}/code", ['code' => 'LAUNCH20'])->assertStatus(422);
});

it('says on the offer whether the book has codes', function () {
    [$id, $token] = dcBook($this);

    $this->getJson("/api/public/books/{$token}/sale")->assertJsonPath('data.has_codes', false);
    dcCode($this, $id);
    $this->getJson("/api/public/books/{$token}/sale")->assertJsonPath('data.has_codes', true);
});

it('shows no offer on the website until the author chooses one', function () {
    [$id, $token] = dcBook($this);
    dcCode($this, $id);

    $this->getJson("/api/public/books/{$token}/sale")->assertOk()->assertJsonPath('data.offer', null)->assertJsonPath('data.has_codes', true);
});

it('lets an author show one code on the website, with the price it makes', function () {
    [$id, $token] = dcBook($this);
    $a = dcCode($this, $id);
    $b = dcCode($this, $id, ['code' => 'BIG30', 'percent' => 30]);

    $this->patchJson("/api/me/books/{$id}/codes/{$a['id']}", ['show_on_site' => true])->assertOk();
    $this->getJson("/api/public/books/{$token}/sale")
        ->assertJsonPath('data.offer.code', 'LAUNCH20')->assertJsonPath('data.offer.percent', 20)
        ->assertJsonPath('data.offer.original', 300000)->assertJsonPath('data.offer.final', 240000);

    $this->patchJson("/api/me/books/{$id}/codes/{$b['id']}", ['show_on_site' => true])->assertOk();
    $this->getJson("/api/public/books/{$token}/sale")->assertJsonPath('data.offer.code', 'BIG30')->assertJsonPath('data.offer.final', 210000);
    expect(BookDiscountCode::find($a['id'])->show_on_site)->toBeFalse();

    $this->patchJson("/api/me/books/{$id}/codes/{$b['id']}", ['show_on_site' => false])->assertOk();
    $this->getJson("/api/public/books/{$token}/sale")->assertJsonPath('data.offer', null);
});

it('does not show a code on the website once it has stopped working', function () {
    [$id, $token] = dcBook($this);
    $a = dcCode($this, $id);
    $this->patchJson("/api/me/books/{$id}/codes/{$a['id']}", ['show_on_site' => true])->assertOk();

    BookDiscountCode::whereKey($a['id'])->update(['ends_at' => now()->subDay()]);

    $this->getJson("/api/public/books/{$token}/sale")->assertJsonPath('data.offer', null);
});

it('keeps another author from changing what a code shows on the website', function () {
    [$id] = dcBook($this);
    $a = dcCode($this, $id);

    Sanctum::actingAs(User::factory()->create());
    $this->patchJson("/api/me/books/{$id}/codes/{$a['id']}", ['show_on_site' => true])->assertNotFound();
    expect(BookDiscountCode::find($a['id'])->show_on_site)->toBeFalse();
});
