<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SermonBook;
use App\Support\BookPdf;
use App\Support\BookReads;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Sharing a published sermon book: the owner's settings, and the public reader's three doors (details, pages, PDF). */
class SermonBookShareController extends Controller
{
    /** Wrong PINs allowed per book per hour before it stops answering. */
    private const MAX_WRONG_PINS = 30;

    /** PUT /api/me/books/{id}/share: turn the link on or off, set or remove the PIN, allow the PDF, or make a new link. */
    public function update(Request $request, int $id): JsonResponse
    {
        $book = SermonBook::where('user_id', $request->user()->id)->whereKey($id)->firstOrFail();
        if ($book->paid_at === null) {
            return response()->json(['message' => 'Publish this book to share it.'], 402);
        }

        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'allow_pdf' => ['sometimes', 'boolean'],
            'free_chapters' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:200'],
            'new_link' => ['sometimes', 'boolean'],
            'pin' => ['sometimes', 'nullable', 'string', 'regex:/^(\d{4})?$/'],
        ], ['pin.regex' => 'The PIN must be 4 digits.']);

        if (! empty($data['new_link'])) {
            $book->share_token = $this->freshToken();
        }
        if (array_key_exists('enabled', $data)) {
            $book->share_on = (bool) $data['enabled'];
        }
        if ($book->share_on && ! $book->share_token) {
            $book->share_token = $this->freshToken();
        }
        if (array_key_exists('allow_pdf', $data)) {
            $book->share_pdf = (bool) $data['allow_pdf'];
        }
        if (array_key_exists('free_chapters', $data)) {
            $book->free_chapters = $data['free_chapters'];
        }
        if ($book->free_chapters !== null) {
            // A book read as a free sample is sold, not given away: the PDF stays off.
            $book->share_pdf = false;
        }
        if (array_key_exists('pin', $data)) {
            $book->share_pin = ($data['pin'] ?? '') === '' ? null : Hash::make($data['pin']);
            Cache::forget($this->lockKey($book));
        }
        $book->save();

        return response()->json(['data' => $book->present()]);
    }

    /** GET /api/public/books/{token}: what a visitor may see before any PIN. */
    public function meta(string $token): JsonResponse
    {
        $book = $this->shared($token);

        return response()->json(['data' => [
            'title' => $book->title,
            'subtitle' => $book->subtitle,
            'author' => $book->author,
            'has_pin' => $book->share_pin !== null,
            'free_chapters' => $book->free_chapters,
            'total_chapters' => count($book->chapters ?? []),
            'made_with_ai' => (bool) ($book->getAttributes()['made_with_ai'] ?? false),
            'reads' => (int) $book->read_count,
            'rating' => \App\Models\SermonBookReview::summary($book->id)['average'],
            'rating_count' => \App\Models\SermonBookReview::summary($book->id)['count'],
            'has_cover' => $book->imagePath('coverprint') !== null,
            'allow_pdf' => (bool) $book->share_pdf,
            'updated_at' => $book->updated_at?->toIso8601String(),
        ]]);
    }

    /** GET /api/public/books/{token}/content: the book itself, after the PIN if there is one (header X-Book-Pin). */
    public function content(Request $request, string $token): JsonResponse
    {
        $book = $this->shared($token);
        if ($refused = $this->pinRefusal($request, $book)) {
            return $refused;
        }

        BookReads::record($book, $request);

        return response()->json(['data' => [
            'title' => $book->title,
            'subtitle' => $book->subtitle,
            'author' => $book->author,
            'design' => $book->design,
            'settings' => $book->settings ?? ['accent' => '#2f6f8f', 'font' => 'auto', 'size' => 1],
            'chapters' => $this->visibleChapters($book),
            'locked' => $book->free_chapters !== null && $book->free_chapters < count($book->chapters ?? []),
            'total_chapters' => count($book->chapters ?? []),
            'has_cover' => $book->imagePath('coverprint') !== null,
            'allow_pdf' => (bool) $book->share_pdf,
            'updated_at' => $book->updated_at?->toIso8601String(),
        ]]);
    }

    /** GET /api/public/books/{token}/cover: the finished front cover picture. It is the same picture the PIN screen shows, so it needs no PIN. */
    public function cover(string $token)
    {
        $book = $this->shared($token);
        $path = $book->imagePath('coverprint');
        abort_unless($path, 404, 'No cover.');

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'public, max-age=300']);
    }

    /** GET /api/public/books/{token}/pdf: the PDF, only if the owner allowed it, and after the PIN. */
    public function pdf(Request $request, string $token)
    {
        $book = $this->shared($token);
        if ($book->free_chapters !== null) {
            return response()->json(['message' => 'Only the free chapters can be read here. The full book is sold by the author.'], 403);
        }
        if (! $book->share_pdf) {
            return response()->json(['message' => 'The author has not turned on the PDF for this book.'], 403);
        }
        if ($refused = $this->pinRefusal($request, $book)) {
            return $refused;
        }
        try {
            $path = BookPdf::make($book);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }

        return Storage::disk('local')->download($path, (Str::slug($book->title) ?: 'book').'.pdf', ['Content-Type' => 'application/pdf']);
    }

    /** The chapters a visitor may be sent. A locked chapter is never put in the answer. */
    protected function visibleChapters(SermonBook $book): array
    {
        $all = array_values($book->chapters ?? []);

        return $book->free_chapters === null ? $all : array_slice($all, 0, $book->free_chapters);
    }

    /** The book behind a link, if the link is on and the book is published. Anything else is a plain 404. */
    protected function shared(string $token): SermonBook
    {
        return SermonBook::where('share_token', $token)->where('share_on', true)->whereNotNull('paid_at')->firstOrFail();
    }

    /** Null when the visitor may read; otherwise the answer to send. Wrong PINs are counted per book. */
    protected function pinRefusal(Request $request, SermonBook $book): ?JsonResponse
    {
        if ($book->share_pin === null) {
            return null;
        }
        $key = $this->lockKey($book);
        if ((int) Cache::get($key, 0) >= self::MAX_WRONG_PINS) {
            return response()->json(['message' => 'Too many wrong PINs. Please try again in an hour.', 'pin_required' => true], 429);
        }

        $given = (string) $request->header('X-Book-Pin', '');
        if ($given !== '' && Hash::check($given, $book->share_pin)) {
            return null;
        }
        if ($given !== '') {
            Cache::put($key, (int) Cache::get($key, 0) + 1, now()->addHour());
        }

        return response()->json(['message' => $given === '' ? 'This book needs a PIN.' : 'That PIN is not right.', 'pin_required' => true], 403);
    }

    private function lockKey(SermonBook $book): string
    {
        return 'bookpin:'.$book->id;
    }

    private function freshToken(): string
    {
        do {
            $token = Str::lower(Str::random(10));
        } while (SermonBook::where('share_token', $token)->exists());

        return $token;
    }
}
