<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Transcribe\BookWriter;
use App\Services\Transcribe\TranscribeFailed;
use App\Support\BookVerses;
use App\Support\ChapterPrompt;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The AI writes one chapter from the author's notes, or reworks the chapter the author already has. Nothing is saved: the author chooses. */
class BookChapterAiController extends Controller
{
    /** The free Groq plan takes about this much text in one request; the other writers take more. */
    private const GROQ_MAX_WORDS = 1800;

    private const MAX_WORDS = 6000;

    /** POST /api/me/books/chapter-ai */
    public function run(Request $request, BookWriter $writer): JsonResponse
    {
        $d = $request->validate([
            'mode' => ['required', Rule::in(ChapterPrompt::MODES)],
            'title' => ['nullable', 'string', 'max:160'],
            'notes' => ['nullable', 'string', 'max:4000'],
            'body' => ['nullable', 'string', 'max:80000'],
            'book_title' => ['nullable', 'string', 'max:200'],
            'outline' => ['nullable', 'array', 'max:80'],
            'outline.*' => ['nullable', 'string', 'max:200'],
            'position' => ['nullable', 'integer', 'min:1', 'max:80'],
            'before' => ['nullable', 'string', 'max:4000'],
            'after' => ['nullable', 'string', 'max:3000'],
            'target' => ['nullable', 'integer', 'min:150', 'max:2500'],
        ]);

        $mode = $d['mode'];
        $body = trim((string) ($d['body'] ?? ''));
        if ($mode === 'write') {
            if (trim((string) ($d['title'] ?? '')) === '' && trim((string) ($d['notes'] ?? '')) === '') {
                abort(422, 'Give the chapter a title or a few notes first.');
            }
        } else {
            $count = ChapterPrompt::words($body);
            if ($count < 20) {
                abort(422, 'This chapter has no text to work on yet.');
            }
            $limit = BookWriter::provider() === 'groq' ? self::GROQ_MAX_WORDS : self::MAX_WORDS;
            if ($count > $limit) {
                abort(422, 'This chapter is too long for the AI to rework in one go. Split it into two chapters first.');
            }
        }

        try {
            $text = trim($writer->chapterHelp($mode, $d + ['target' => 700]));
        } catch (TranscribeFailed $e) {
            abort(503, $e->getMessage());
        }

        if ($text === '') {
            abort(503, 'The AI gave no text this time. Please try again.');
        }
        if (preg_match('/^REFUSE\b/i', $text)) {
            abort(422, "We can't write that chapter. Try different notes.");
        }
        if ($mode === 'write' || $mode === 'scripture') {
            $text = BookVerses::fill($text)['text'];
        }

        return response()->json(['data' => ['text' => $text]]);
    }
}
