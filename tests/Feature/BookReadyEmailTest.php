<?php

use App\Models\SermonBook;
use App\Models\User;
use App\Notifications\RezlifyEmail;
use App\Support\Emails;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    $this->author = User::factory()->create();
    Sanctum::actingAs($this->author);
});

function rdBook($t): SermonBook
{
    $id = $t->postJson('/api/me/books', ['title' => 'Not Bankrupt of Grace'])->assertCreated()->json('data.id');

    return SermonBook::findOrFail($id);
}

it('tells the author their written book is ready, with the way back to it', function () {
    $book = rdBook($this);

    Emails::bookWritten($book, 'write', true);

    Notification::assertSentToTimes($this->author, RezlifyEmail::class, 1);
    Notification::assertSentTo($this->author, RezlifyEmail::class, fn ($n) => $n->kind === 'book_ai_ready'
        && str_contains($n->subject, 'Not Bankrupt of Grace') && $n->actionPath === "/account/website/books/{$book->id}"
        && str_contains($n->lines[0], 'has been written'));
});

it('says the author\'s text is safe when the writing or the tidy stops', function () {
    $book = rdBook($this);

    Emails::bookWritten($book, 'write', false, 'The writing service is busy right now.');
    Emails::bookWritten($book, 'tidy', false);

    Notification::assertSentToTimes($this->author, RezlifyEmail::class, 2);
    Notification::assertSentTo($this->author, RezlifyEmail::class, fn ($n) => $n->kind === 'book_ai_failed'
        && $n->lines[0] === 'The writing service is busy right now.' && str_contains($n->lines[1], 'carry on writing'));
    Notification::assertSentTo($this->author, RezlifyEmail::class, fn ($n) => $n->kind === 'book_ai_failed'
        && str_contains($n->subject, 'tidy') && ! str_contains(implode(' ', $n->lines), 'carry on writing'));
});

it('sends nothing for a book that no longer exists', function () {
    Emails::bookWritten(null, 'write', true);

    Notification::assertNothingSent();
});
