<?php

use App\Models\SermonBookReview;
use App\Support\BookRating;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('says there are no ratings for a book nobody has reviewed', function () {
    expect(BookRating::of(987654))->toBe(['rating' => null, 'rating_count' => 0]);
});

it('averages the reviews readers can see and leaves hidden ones out', function () {
    foreach ([[1, 'a', 5, false], [1, 'b', 4, false], [1, 'c', 1, true], [2, 'd', 2, false]] as [$book, $who, $stars, $hidden]) {
        SermonBookReview::forceCreate(['sermon_book_id' => $book, 'visitor' => str_repeat($who, 40), 'name' => 'Reader', 'rating' => $stars, 'hidden' => $hidden]);
    }

    expect(BookRating::of(1))->toBe(['rating' => 4.5, 'rating_count' => 2])
        ->and(BookRating::of(2))->toBe(['rating' => 2.0, 'rating_count' => 1]);
});
