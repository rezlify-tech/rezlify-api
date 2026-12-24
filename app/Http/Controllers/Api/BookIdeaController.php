<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\PlanIdeaBook;
use App\Models\SermonBook;
use App\Services\Transcribe\BookWriter;
use App\Support\AppSettings;
use App\Support\IdeaBook;
use App\Support\IdeaKinds;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** "Write a book with AI": start a book from an idea. The plan, the writing and the review use the same screens as a book made from a recording. */
class BookIdeaController extends Controller
{
    /** POST /api/me/books/ai */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', 'string', Rule::in(IdeaKinds::keys())],
            'idea' => ['required', 'string', 'min:15', 'max:2000'],
            'title' => ['nullable', 'string', 'max:160'],
            'author' => ['nullable', 'string', 'max:100'],
            'audience' => ['nullable', 'string', 'max:200'],
            'tone' => ['nullable', 'string', Rule::in(IdeaKinds::TONES)],
            'length' => ['nullable', 'string', Rule::in(array_keys(IdeaKinds::LENGTHS))],
        ], [
            'kind.required' => 'Choose what kind of book it is.',
            'idea.required' => 'Tell us what the book is about.',
            'idea.min' => 'Tell us a little more about the book you want: at least a sentence.',
        ]);

        if (! BookWriter::enabled()) {
            return response()->json(['message' => 'Writing with AI is not switched on yet. Please try again later.'], 503);
        }

        // The limits are settings an admin can change; 0 switches the AI writer off.
        $perPerson = (int) AppSettings::get('book_ai_daily_person');
        $everyone = (int) AppSettings::get('book_ai_daily_all');
        if ($perPerson < 1 || $everyone < 1) {
            return response()->json(['message' => 'Writing with AI is switched off for now. Please try again later.'], 503);
        }

        $userId = $request->user()->id;
        if (SermonBook::where('user_id', $userId)->count() >= SermonBook::MAX_PER_PERSON) {
            throw ValidationException::withMessages(['idea' => 'You have reached the most books you can keep. Delete one you no longer need.']);
        }

        // The free writing services are limited, so each person gets a few new AI books a day, and so does the whole site.
        $since = now()->subDay();
        $mine = SermonBook::where('user_id', $userId)->whereNotNull('ai_brief')->where('created_at', '>=', $since)->count();
        // Past the day's free books a paid one is used. Paid books are not held back by the site-wide limit.
        $paid = $mine >= $perPerson;
        if ($paid && \App\Support\AiAllowance::left($userId, 'book') < 1) {
            $words = 'You can start '.$perPerson.' AI '.($perPerson === 1 ? 'book' : 'books').' a day. Please come back tomorrow.';
            \App\Support\AiAllowance::offer('book', $words, 422, 'idea');
            throw ValidationException::withMessages(['idea' => $words]);
        }
        if (! $paid && SermonBook::whereNotNull('ai_brief')->where('created_at', '>=', $since)->count() >= $everyone) {
            throw ValidationException::withMessages(['idea' => 'The AI writer is very busy today. Please try again tomorrow.']);
        }

        $title = trim((string) ($data['title'] ?? ''));
        $brief = [
            'kind' => $data['kind'],
            'idea' => trim($data['idea']),
            'title' => $title,
            'title_from_ai' => $title === '',
            'audience' => trim((string) ($data['audience'] ?? '')),
            'tone' => $data['tone'] ?? 'warm',
            'length' => $data['length'] ?? 'standard',
        ];

        $book = new SermonBook([
            'title' => $title !== '' ? $title : 'My new book',
            'author' => isset($data['author']) ? trim($data['author']) : null,
            'design' => 'classic',
            'settings' => ['accent' => '#2f6f8f', 'font' => 'auto', 'size' => 1],
            'chapters' => [],
        ]);
        $book->user_id = $userId;
        $book->ai_brief = json_encode($brief, JSON_UNESCAPED_UNICODE);
        $book->made_with_ai = true;
        $this->startPlan($book);
        if ($paid) {
            \App\Support\AiAllowance::spend($userId, 'book');
        }
        $book->save();

        PlanIdeaBook::dispatchAfterResponse($book->id);

        return response()->json(['data' => $book->present()], 201);
    }

    /** POST /api/me/books/{id}/ai/replan: plan again after a failure, or when the author does not like the plan. */
    public function replan(Request $request, int $id): JsonResponse
    {
        $book = SermonBook::where('user_id', $request->user()->id)->whereKey($id)->firstOrFail();
        $stage = is_array($book->ai_draft) ? ($book->ai_draft['stage'] ?? null) : null;

        $allowed = IdeaBook::brief($book) !== null
            && (($book->ai_status === 'failed' && $stage !== 'writing') || ($book->ai_status === 'ready' && $stage === 'outline'));
        if (! $allowed) {
            return response()->json(['message' => 'This book cannot be planned again right now.'], 422);
        }
        if (! BookWriter::enabled()) {
            return response()->json(['message' => 'Writing with AI is not switched on yet. Please try again later.'], 503);
        }

        $this->startPlan($book);
        $book->save();

        PlanIdeaBook::dispatchAfterResponse($book->id);

        return response()->json(['data' => $book->present()], 202);
    }

    private function startPlan(SermonBook $book): void
    {
        $book->ai_status = 'working';
        $book->ai_progress = 0;
        $book->ai_error = null;
        $book->ai_strength = 'bkplan';
        $book->ai_draft = null;
    }
}
