<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EventPage;
use App\Support\Line;
use Illuminate\Http\JsonResponse;

class EventLineController extends Controller
{
    /** POST /api/events/{slug}/line : asked once, when someone starts to book. */
    public function join(string $slug): JsonResponse
    {
        abort_unless(EventPage::query()->where('slug', $slug)->where('status', 'open')->live()->exists(), 404);

        return response()->json(['data' => Line::take($slug)]);
    }
}
