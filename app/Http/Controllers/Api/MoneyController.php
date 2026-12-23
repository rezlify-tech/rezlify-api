<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\MoneyLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The signed-in person's own transaction history in Studio: money in, sent to their bank, and paid to Rezlify. */
class MoneyController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = MoneyLedger::query()
            ->where('m.owner_id', $request->user()->id)
            ->whereIn('m.source', MoneyLedger::STUDIO_SOURCES)
            // Refunds show on the sale itself; unfinished checkouts aren't money.
            ->whereIn('m.kind', ['sale', 'charge', 'payout'])
            ->where(fn ($q) => $q->where('m.kind', 'payout')->orWhereIn('m.status', ['paid', 'refunded', 'refund_due']));
        MoneyLedger::filter($query, $request->only(['kind', 'source', 'from', 'to']));

        $sum = fn (string $column, string $kind, string $status) => (int) (clone $query)->where('m.kind', $kind)->where('m.status', $status)->sum("m.{$column}");
        $totals = [
            'money_in' => $sum('share', 'sale', 'paid'),
            'sent_to_bank' => $sum('gross', 'payout', 'sent'),
            'paid_to_rezlify' => $sum('gross', 'charge', 'paid'),
        ];

        $page = $query->orderByDesc('m.happened_at')->orderBy('m.source')->orderBy('m.reference')->paginate(15);

        return response()->json([
            'data' => collect($page->items())->map(fn ($r) => [
                'kind' => $r->kind,
                'source' => $r->source,
                'title' => $r->title,
                'party' => $r->party,
                'gross' => (int) $r->gross,
                'fees' => $r->kind === 'sale' ? max(0, (int) $r->gross - (int) $r->share) : 0,
                'amount' => (int) ($r->kind === 'sale' ? $r->share : $r->gross),
                'status' => $r->status,
                'at' => MoneyLedger::iso($r->happened_at),
            ])->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'totals' => $totals],
        ]);
    }
}
