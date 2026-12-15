<?php

namespace App\Http\Controllers\Api;

use App\Models\SermonBook;
use App\Models\SermonBookReview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** What readers say about a shared book: readers who opened it may leave one review, and the author may hide any of them. */
class SermonBookReviewController extends SermonBookShareController
{
    private const SHOWN = 30;

    /** GET /api/public/books/{token}/reviews: the average and the latest reviews, behind the PIN if there is one. */
    public function index(Request $request, string $token): JsonResponse
    {
        $book = $this->shared($token);
        if ($refused = $this->pinRefusal($request, $book)) {
            return $refused;
        }

        return response()->json(['data' => $this->payload($book, $this->visitor($request, $book))]);
    }

    /** POST /api/public/books/{token}/reviews: leave a review, or change the one this reader left before. */
    public function store(Request $request, string $token): JsonResponse
    {
        $book = $this->shared($token);
        if ($refused = $this->pinRefusal($request, $book)) {
            return $refused;
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:60'],
            'rating' => ['required', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', 'max:600'],
        ]);

        $visitor = $this->visitor($request, $book);
        if ($visitor === null || ! $this->hasRead($book, $visitor)) {
            return response()->json(['message' => 'Open the book on this phone first, then you can review it.'], 403);
        }

        $comment = trim(strip_tags((string) ($data['comment'] ?? '')));
        SermonBookReview::updateOrCreate(
            ['sermon_book_id' => $book->id, 'visitor' => $visitor],
            ['name' => trim(strip_tags($data['name'])), 'rating' => (int) $data['rating'], 'comment' => $comment === '' ? null : $comment],
        );

        return response()->json(['data' => $this->payload($book, $visitor)]);
    }

    /** GET /api/me/books/{id}/reviews: every review of the author's book, hidden ones too. */
    public function mine(Request $request, int $id): JsonResponse
    {
        $book = SermonBook::where('user_id', $request->user()->id)->whereKey($id)->firstOrFail();

        return response()->json(['data' => $this->ownerPayload($book)]);
    }

    /** PUT /api/me/books/{id}/reviews/{review}: hide a review from readers, or show it again. */
    public function hide(Request $request, int $id, int $review): JsonResponse
    {
        $book = SermonBook::where('user_id', $request->user()->id)->whereKey($id)->firstOrFail();
        $data = $request->validate(['hidden' => ['required', 'boolean']]);
        SermonBookReview::where('sermon_book_id', $book->id)->whereKey($review)->firstOrFail()->update(['hidden' => (bool) $data['hidden']]);

        return response()->json(['data' => $this->ownerPayload($book)]);
    }

    /** The reader's own id for this book, or null when the browser sent none. */
    private function visitor(Request $request, SermonBook $book): ?string
    {
        $id = (string) $request->header('X-Reader', '');

        return preg_match('/^[A-Za-z0-9_-]{16,64}$/', $id) ? sha1($book->id.'|'.$id) : null;
    }

    private function hasRead(SermonBook $book, string $visitor): bool
    {
        return DB::table('sermon_book_reads')->where('sermon_book_id', $book->id)->where('visitor', $visitor)->exists();
    }

    private function payload(SermonBook $book, ?string $visitor): array
    {
        $summary = SermonBookReview::summary($book->id);
        $mine = $visitor ? SermonBookReview::where('sermon_book_id', $book->id)->where('visitor', $visitor)->first() : null;

        return [
            'average' => $summary['average'],
            'count' => $summary['count'],
            'reviews' => SermonBookReview::where('sermon_book_id', $book->id)->where('hidden', false)->latest('id')->limit(self::SHOWN)->get()
                ->map(fn ($r) => ['name' => $r->name, 'rating' => $r->rating, 'comment' => $r->comment, 'created_at' => $r->created_at?->toIso8601String()])->all(),
            'can_review' => $visitor !== null && $this->hasRead($book, $visitor),
            'mine' => $mine ? ['name' => $mine->name, 'rating' => $mine->rating, 'comment' => $mine->comment] : null,
        ];
    }

    private function ownerPayload(SermonBook $book): array
    {
        $summary = SermonBookReview::summary($book->id);

        return [
            'average' => $summary['average'],
            'count' => $summary['count'],
            'reviews' => SermonBookReview::where('sermon_book_id', $book->id)->latest('id')->limit(100)->get()
                ->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'rating' => $r->rating, 'comment' => $r->comment, 'hidden' => $r->hidden, 'created_at' => $r->created_at?->toIso8601String()])->all(),
        ];
    }
}
