<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\PlanSermonBook;
use App\Jobs\WriteSermonBook;
use App\Models\SermonBook;
use App\Services\Transcribe\BookWriter;
use App\Support\SpokenCleanup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Write it as a book": a plan the author can change, then the chapters written from it. The finished chapters wait
 * as a draft and are accepted or discarded through the same tidy routes as the AI tidy.
 */
class SermonBookWriteController extends Controller
{
    /** POST /api/me/books/{id}/write/plan: reads the teaching and proposes the chapters. */
    public function plan(Request $request, int $id): JsonResponse
    {
        $book = $this->mine($request, $id);

        if ($book->ai_status === 'working' || $book->transcript_status === 'working') {
            return response()->json(['message' => 'This book is already being worked on. Please wait for it to finish.'], 422);
        }
        $text = implode(' ', array_map(fn ($c) => (string) ($c['body'] ?? ''), (array) $book->chapters));
        if (SpokenCleanup::wordCount($text) < 150) {
            return response()->json(['message' => 'Add at least a few paragraphs of text before writing the book.'], 422);
        }
        if (! BookWriter::enabled()) {
            return response()->json(['message' => 'Writing the book with AI is not switched on yet. Please try again later.'], 503);
        }

        $book->ai_status = 'working';
        $book->ai_progress = 0;
        $book->ai_error = null;
        $book->ai_strength = 'bkplan';
        $book->ai_draft = null;
        $book->save();

        PlanSermonBook::dispatchAfterResponse($book->id);

        return response()->json(['data' => $book->present()], 202);
    }

    /** GET /api/me/books/{id}/write: the proposed chapters, waiting for the author to look at them. */
    public function outline(Request $request, int $id): JsonResponse
    {
        $book = $this->mine($request, $id);
        $draft = $book->ai_draft;
        abort_unless($book->ai_status === 'ready' && is_array($draft) && ($draft['stage'] ?? '') === 'outline', 404, 'There is no plan to look at.');

        return response()->json(['data' => [
            'title' => $draft['title'],
            'subtitle' => $draft['subtitle'],
            'blurb' => $draft['blurb'],
            'parts' => count((array) $draft['parts']),
            'words' => $draft['words'],
            'chapters' => $draft['outline'],
        ]]);
    }

    /** POST /api/me/books/{id}/write/start: writes the chapters of the plan the author approved. */
    public function start(Request $request, int $id): JsonResponse
    {
        $book = $this->mine($request, $id);
        $draft = $book->ai_draft;
        if ($book->ai_status !== 'ready' || ! is_array($draft) || ($draft['stage'] ?? '') !== 'outline') {
            return response()->json(['message' => 'Make the chapter plan first.'], 422);
        }

        $data = $request->validate([
            'scripture' => ['sometimes', 'boolean'],
            'length' => ['required', 'in:shorter,fuller'],
            'chapters' => ['required', 'array', 'min:1', 'max:14'],
            'chapters.*.title' => ['required', 'string', 'max:90'],
            'chapters.*.points' => ['sometimes', 'array', 'max:12'],
            'chapters.*.points.*' => ['string', 'max:300'],
            'chapters.*.sources' => ['required', 'array', 'min:1', 'max:30'],
            'chapters.*.sources.*' => ['integer', 'min:1'],
        ]);

        $parts = count((array) $draft['parts']);
        foreach ($data['chapters'] as $c) {
            foreach ($c['sources'] as $n) {
                if ($n > $parts) {
                    return response()->json(['message' => 'A chapter points to a part of the teaching that does not exist.'], 422);
                }
            }
        }

        $draft['stage'] = 'writing';
        $draft['scripture'] = ! empty($data['scripture']);
        $draft['length'] = $data['length'];
        $draft['outline'] = array_map(fn ($c) => [
            'title' => trim($c['title']),
            'points' => array_values($c['points'] ?? []),
            'sources' => array_values(array_unique($c['sources'])),
        ], $data['chapters']);

        $book->ai_draft = $draft;
        $book->ai_status = 'working';
        $book->ai_progress = 0;
        $book->ai_error = null;
        $book->ai_strength = 'bk'.($draft['scripture'] ? 'b' : '').($data['length'] === 'shorter' ? 's' : 'f');
        $book->save();

        WriteSermonBook::dispatchAfterResponse($book->id);

        return response()->json(['data' => $book->present()], 202);
    }

    /** POST /api/me/books/{id}/write/retry: carries on writing after a failure, keeping the chapters already written. */
    public function retry(Request $request, int $id): JsonResponse
    {
        $book = $this->mine($request, $id);
        $draft = $book->ai_draft;
        if ($book->ai_status !== 'failed' || ! is_array($draft) || ($draft['stage'] ?? '') !== 'writing') {
            return response()->json(['message' => 'There is no book to carry on with.'], 422);
        }

        $book->ai_status = 'working';
        $book->ai_error = null;
        $book->save();

        WriteSermonBook::dispatchAfterResponse($book->id);

        return response()->json(['data' => $book->present()], 202);
    }

    private function mine(Request $request, int $id): SermonBook
    {
        return SermonBook::where('user_id', $request->user()->id)->whereKey($id)->firstOrFail();
    }
}
