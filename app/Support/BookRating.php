<?php

namespace App\Support;

use App\Models\SermonBookReview;
use Throwable;

/** A book's star rating as the buying page and the shelf show it. Never breaks a page: with no reviews, or no review table yet, it says there are none. */
class BookRating
{
    /** @return array{rating: float|null, rating_count: int} */
    public static function of(int $bookId): array
    {
        try {
            $s = SermonBookReview::summary($bookId);

            return ['rating' => $s['average'], 'rating_count' => $s['count']];
        } catch (Throwable) {
            return ['rating' => null, 'rating_count' => 0];
        }
    }
}
