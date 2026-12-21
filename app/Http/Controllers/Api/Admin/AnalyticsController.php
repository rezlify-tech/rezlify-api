<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Support\AnalyticsReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /api/admin/analytics?period=today|week|month : who visited rezlify.com and studio.rezlify.com, and what they used. */
class AnalyticsController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $period = in_array($request->query('period'), ['today', 'week', 'month'], true) ? (string) $request->query('period') : 'week';

        return response()->json(['data' => AnalyticsReport::build($period)]);
    }
}
