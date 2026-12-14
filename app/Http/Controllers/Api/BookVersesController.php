<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\BookVerses;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Fills in and checks the Bible verses in text the author is about to paste into a book. */
class BookVersesController extends Controller
{
    /** POST /api/me/books/verses */
    public function fill(Request $request): JsonResponse
    {
        $data = $request->validate(['text' => ['required', 'string', 'max:600000']]);

        return response()->json(['data' => BookVerses::fill($data['text'])]);
    }
}
