<?php

use App\Models\Setting;
use App\Models\SermonBookPurchase;
use App\Models\User;
use App\Support\AppSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    config(['services.paystack.secret_key' => 'sk_test_price', 'services.paystack.base_url' => 'https://api.paystack.co']);
    Sanctum::actingAs(User::factory()->create());
});

function prBook($t): int
{
    $id = $t->postJson('/api/me/books', ['title' => 'Walking in Grace'])->assertCreated()->json('data.id');
    $t->patchJson("/api/me/books/{$id}", ['chapters' => [['id' => 'a', 'title' => 'One', 'body' => 'Some words here.']]])->assertOk();

    return $id;
}

it('starts at 1,000 naira until an admin changes it', function () {
    expect(AppSettings::get('book_publish_price_naira'))->toBe(1000);
    $id = prBook($this);

    expect($this->getJson("/api/me/books/{$id}")->json('data.price'))->toBe(1000);
});

it('uses the price an admin sets, in what the app shows and in what Paystack is asked for', function () {
    Setting::set('book_publish_price_naira', 2500);
    Http::fake(['*/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/b', 'reference' => 'x']])]);
    $id = prBook($this);

    expect($this->getJson("/api/me/books/{$id}")->json('data.price'))->toBe(2500);
    $this->postJson("/api/me/books/{$id}/publish")->assertCreated();

    expect(SermonBookPurchase::firstOrFail()->amount)->toBe(250000);
    Http::assertSent(fn ($r) => str_contains($r->url(), '/transaction/initialize') && $r['amount'] === 250000);
});

it('only accepts a sensible price in the admin form', function () {
    $check = fn ($v) => Validator::make(['book_publish_price_naira' => $v], AppSettings::rules())->passes();

    expect($check(1500))->toBeTrue()
        ->and($check(99))->toBeFalse()
        ->and($check(100001))->toBeFalse()
        ->and($check('abc'))->toBeFalse();
});
