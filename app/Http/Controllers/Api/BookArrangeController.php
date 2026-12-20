<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Transcribe\TextEditor;
use App\Services\Transcribe\TranscribeFailed;
use App\Support\BookArrange;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Finds the chapters in a book the author has already written, without changing a word of it. */
class BookArrangeController extends Controller
{
    /** POST /api/me/books/arrange */
    public function arrange(Request $request, TextEditor $editor): JsonResponse
    {
        $data = $request->validate(['text' => ['required', 'string', 'max:600000']]);

        $paras = BookArrange::paragraphs($data['text']);
        if (count($paras) < 2) {
            return response()->json(['data' => ['chapters' => []]]);
        }

        try {
            $starts = $editor->chapterStarts(BookArrange::lines($paras));
        } catch (TranscribeFailed $e) {
            abort(503, $e->getMessage());
        }

        return response()->json(['data' => ['chapters' => BookArrange::build($paras, $starts)]]);
    }
}
