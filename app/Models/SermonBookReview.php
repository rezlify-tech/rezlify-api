<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SermonBookReview extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['hidden' => 'boolean', 'rating' => 'integer'];
    }

    /** The average and number of reviews readers can see (hidden ones left out). @return array{average: float|null, count: int} */
    public static function summary(int $bookId): array
    {
        $row = static::where('sermon_book_id', $bookId)->where('hidden', false)->selectRaw('count(*) as n, avg(rating) as a')->first();
        $n = (int) ($row?->getAttributes()['n'] ?? 0);

        return ['average' => $n > 0 ? round((float) $row->getAttributes()['a'], 1) : null, 'count' => $n];
    }
}
