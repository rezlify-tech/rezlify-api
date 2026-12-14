<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\OwnerSite;
use App\Support\SiteHistory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** POST /api/me/site/undo and /api/me/site/redo: one step back or forward in the builder. */
class SiteHistoryController extends Controller
{
    public function undo(Request $request): JsonResponse
    {
        return $this->step($request, 'undo', 'redo', 'Undone.', 'There is nothing to undo.');
    }

    public function redo(Request $request): JsonResponse
    {
        return $this->step($request, 'redo', 'undo', 'Redone.', 'There is nothing to redo.');
    }

    private function step(Request $request, string $from, string $to, string $done, string $none): JsonResponse
    {
        $site = OwnerSite::resolve($request);
        abort_unless(SiteHistory::move($site, $from, $to), 422, $none);

        return response()->json(['data' => $site->fresh()->present(), 'message' => $done]);
    }
}
