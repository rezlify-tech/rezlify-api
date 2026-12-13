<?php

use App\Models\SermonBook;
use App\Models\User;
use App\Notifications\RezlifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    Notification::fake();
    config(['services.paystack.secret_key' => 'sk_test_em', 'services.paystack.base_url' => 'https://api.paystack.co']);
    $this->author = User::factory()->create();
    Sanctum::actingAs($this->author);
});

function emSale($t, string $status = 'success'): array
{
    Http::fake([
        '*/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/em1', 'reference' => 'x']]),
        '*/transaction/verify/*' => Http::response(['status' => true, 'data' => ['status' => $status, 'amount' => $status === 'success' ? 300000 : 0, 'currency' => 'NGN', 'fees' => 6000]]),
    ]);
    $id = $t->postJson('/api/me/books', ['title' => 'The Blueprint'])->assertCreated()->json('data.id');
    $t->patchJson("/api/me/books/{$id}", ['chapters' => [['id' => 'a', 'title' => 'One', 'body' => 'Some words here.']]])->assertOk();
    $book = SermonBook::findOrFail($id);
    $book->paid_at = now();
    $book->save();
    $t->putJson("/api/me/books/{$id}/sale", ['price' => 3000])->assertOk();
    $token = (string) SermonBook::findOrFail($id)->share_token;
    $ref = $t->postJson("/api/public/books/{$token}/buy", ['email' => 'ada@example.com'])->json('data.reference');

    return [$ref, $token, $id];
}

it('emails the reader a receipt with the way back to the download, and tells the author, once', function () {
    [$ref, $token] = emSale($this);

    $this->postJson("/api/public/book-sales/{$ref}/check")->assertOk();
    $this->postJson("/api/public/book-sales/{$ref}/check")->assertOk();

    Notification::assertSentOnDemandTimes(RezlifyEmail::class, 1);
    Notification::assertSentOnDemand(RezlifyEmail::class, fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === 'ada@example.com'
        && $n->kind === 'book_sale_buyer' && $n->actionPath === "/buy/{$token}?paid={$ref}" && str_contains($n->lines[0], '₦3,000'));
    Notification::assertSentToTimes($this->author, RezlifyEmail::class, 1);
    Notification::assertSentTo($this->author, RezlifyEmail::class, fn ($n) => $n->kind === 'book_sale_author' && str_contains($n->lines[1], '₦2,790'));
});

it('sends nothing while the payment has not gone through', function () {
    [$ref] = emSale($this, 'abandoned');

    $this->postJson("/api/public/book-sales/{$ref}/check")->assertOk();

    Notification::assertNothingSent();
});
