<?php

use App\Models\SermonBook;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function rcBook(): SermonBook
{
    $owner = User::factory()->create();

    return SermonBook::forceCreate([
        'user_id' => $owner->id,
        'title' => 'Winning in 2027',
        'paid_at' => now(),
        'share_on' => true,
        'share_token' => 'abcde12345',
    ]);
}

it('counts each reader once, however many times they open the book', function () {
    $book = rcBook();
    $mine = ['X-Reader' => 'reader-aaaaaaaaaaaaaaaa'];
    $other = ['X-Reader' => 'reader-bbbbbbbbbbbbbbbb'];

    $this->withHeaders($mine)->getJson('/api/public/books/abcde12345/content')->assertOk();
    $this->withHeaders($mine)->getJson('/api/public/books/abcde12345/content')->assertOk();
    $this->withHeaders($other)->getJson('/api/public/books/abcde12345/content')->assertOk();

    expect((int) $book->fresh()->read_count)->toBe(2);
    $this->getJson('/api/public/books/abcde12345')->assertOk()->assertJsonPath('data.reads', 2);
});

it('does not count someone who was turned away at the PIN', function () {
    $book = rcBook();
    $book->forceFill(['share_pin' => bcrypt('1234')])->save();

    $this->withHeaders(['X-Reader' => 'reader-cccccccccccccccc'])->getJson('/api/public/books/abcde12345/content')->assertStatus(403);

    expect((int) $book->fresh()->read_count)->toBe(0);
});
