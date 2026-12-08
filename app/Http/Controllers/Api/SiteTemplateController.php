<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\SiteTemplates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The designs a new website can start from. Public: the picker is shown before any website exists.
 *
 *   GET /api/site-templates                     { data: { categories: [...], templates: [{ key, name, category, blurb, accent, mode, pages }] } }
 *   GET /api/site-templates/{key}/preview?mode  the design filled with its starter words, shaped like a published site
 */
class SiteTemplateController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => SiteTemplates::catalogue()])->header('Cache-Control', 'public, max-age=300');
    }

    public function preview(Request $request, string $key): JsonResponse
    {
        $request->validate(['mode' => ['sometimes', Rule::in(['light', 'dark'])]]);
        $preview = SiteTemplates::preview($key, $request->query('mode'));
        abort_unless($preview, 404, 'We don\'t have that design.');

        return response()->json(['data' => $preview])->header('Cache-Control', 'public, max-age=300');
    }
}
