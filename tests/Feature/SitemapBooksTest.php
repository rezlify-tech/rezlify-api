<?php

use App\Models\SermonBook;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function smBook($t, string $token, bool $shared, ?int $price): void
{
    $id = $t->postJson('/api/me/books', ['title' => 'Grace '.$token])->assertCreated()->json('data.id');
    $book = SermonBook::findOrFail($id);
    $book->paid_at = now();
    $book->sale_price = $price;
    $book->share_token = $token;
    $book->share_on = $shared;
    $book->save();
}

it('lists books on sale that their authors share, and no others', function () {
    Sanctum::actingAs(User::factory()->create());
    smBook($this, 'aaaaaaaaaa', true, 2000);
    smBook($this, 'bbbbbbbbbb', false, 2000);
    smBook($this, 'cccccccccc', true, null);
    Cache::forget('sitemap:v4');

    $tokens = collect($this->getJson('/api/sitemap')->assertOk()->json('books'))->pluck('token')->all();

    expect($tokens)->toBe(['aaaaaaaaaa']);
});
