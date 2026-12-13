<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\TidySermonBook;
use App\Models\SermonBook;
use App\Services\Transcribe\TextEditor;
use App\Support\SpokenCleanup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The AI tidy of a book's text: start it, look at the result, and accept it or let it go. */
class SermonBookTidyController extends Controller
{
    /** POST /api/me/books/{id}/tidy {strength: light|full} */
    public function start(Request $request, int $id): JsonResponse
    {
        $book = $this->mine($request, $id);
        $data = $request->validate(['strength' => ['required', 'in:light,full'], 'scripture' => ['sometimes', 'boolean'], 'quotes' => ['sometimes', 'boolean']]);

        if ($book->ai_status === 'working' || $book->transcript_status === 'working') {
            return response()->json(['message' => 'This book is already being worked on. Please wait for it to finish.'], 422);
        }
        $text = implode(' ', array_map(fn ($c) => (string) ($c['body'] ?? ''), (array) $book->chapters));
        if (SpokenCleanup::wordCount($text) < 150) {
            return response()->json(['message' => 'Add at least a few paragraphs of text before tidying.'], 422);
        }
        if (! TextEditor::enabled()) {
            return response()->json(['message' => 'The AI tidy is not switched on yet. Please try again later.'], 503);
        }

        $book->ai_status = 'working';
        $book->ai_progress = 0;
        $book->ai_error = null;
        // After the strength: b = Bible passages are put in (sermon books only), q = quotable lines are marked. The column is short, so they are letters.
        $passages = ! empty($data['scripture']) && ($book->settings['kind'] ?? '') === 'sermon';
        $book->ai_strength = $data['strength'].($passages ? 'b' : '').(! empty($data['quotes']) ? 'q' : '');
        $book->ai_draft = null;
        $book->save();

        TidySermonBook::dispatchAfterResponse($book->id);

        return response()->json(['data' => $book->present()], 202);
    }

    /** GET /api/me/books/{id}/tidy: the tidied version waiting to be accepted. */
    public function show(Request $request, int $id): JsonResponse
    {
        $book = $this->mine($request, $id);
        abort_unless($book->ai_status === 'ready' && is_array($book->ai_draft), 404, 'There is nothing to review.');

        return response()->json(['data' => $book->ai_draft]);
    }

    /** POST /api/me/books/{id}/tidy/accept: the tidied chapters replace the book's text. The title is never changed. */
    public function accept(Request $request, int $id): JsonResponse
    {
        $book = $this->mine($request, $id);
        $draft = $book->ai_draft;
        if ($book->ai_status !== 'ready' || ! is_array($draft) || empty($draft['chapters'])) {
            return response()->json(['message' => 'There is nothing to accept.'], 422);
        }

        $book->chapters = $draft['chapters'];
        $back = array_merge(['blurb' => '', 'bio' => '', 'church' => '', 'link' => ''], (array) ($book->back ?? []));
        if (trim((string) ($back['blurb'] ?? '')) === '' && ! empty($draft['blurb'])) {
            $back['blurb'] = $draft['blurb'];
            $book->back = $back;
        }
        $this->clear($book);
        $book->save();

        return response()->json(['data' => $book->present()]);
    }

    /** POST /api/me/books/{id}/tidy/discard: keep the author's own text; also clears a failed tidy. */
    public function discard(Request $request, int $id): JsonResponse
    {
        $book = $this->mine($request, $id);
        $this->clear($book);
        $book->save();

        return response()->json(['data' => $book->present()]);
    }

    private function clear(SermonBook $book): void
    {
        $book->ai_status = null;
        $book->ai_progress = 0;
        $book->ai_error = null;
        $book->ai_strength = null;
        $book->ai_draft = null;
    }

    private function mine(Request $request, int $id): SermonBook
    {
        return SermonBook::where('user_id', $request->user()->id)->whereKey($id)->firstOrFail();
    }
}
