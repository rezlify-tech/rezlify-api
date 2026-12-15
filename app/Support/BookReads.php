<?php

namespace App\Support;

use App\Models\SermonBook;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Counts each person once per book. A failure here never stops someone reading. */
class BookReads
{
    public static function record(SermonBook $book, Request $request): void
    {
        try {
            $id = (string) $request->header('X-Reader', '');
            if (! preg_match('/^[A-Za-z0-9_-]{16,64}$/', $id)) {
                $id = 'ip:'.$request->ip();
            }
            $new = DB::table('sermon_book_reads')->insertOrIgnore([
                'sermon_book_id' => $book->id,
                'visitor' => sha1($book->id.'|'.$id),
                'created_at' => now(),
            ]);
            if ($new > 0) {
                DB::table($book->getTable())->where('id', $book->id)->increment('read_count');
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
