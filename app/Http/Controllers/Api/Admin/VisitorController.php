<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Support\VisitorReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Who visited rezlify.com and studio.rezlify.com, and what each visitor opened. */
class VisitorController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $d = $request->validate([
            'period' => ['nullable', 'in:today,week,month'],
            'site' => ['nullable', 'in:all,main,studio'],
            'signed' => ['nullable', 'boolean'],
            'q' => ['nullable', 'string', 'max:60'],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);

        return response()->json(['data' => VisitorReport::list(
            $d['period'] ?? 'week', $d['site'] ?? 'all', (bool) ($d['signed'] ?? false), $d['q'] ?? '', (int) ($d['page'] ?? 1),
        )]);
    }

    public function show(string $visitor): JsonResponse
    {
        $detail = VisitorReport::detail($visitor);
        abort_if($detail === null, 404, 'No visits found for that visitor.');

        return response()->json(['data' => $detail]);
    }
}
