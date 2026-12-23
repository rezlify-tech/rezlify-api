<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Support\MoneyLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Every payment on Rezlify in one list, for staff who handle money. */
class TransactionController extends Controller
{
    private const STATUSES = ['paid', 'pending', 'failed', 'refunded', 'refund_due', 'sent', 'sending'];

    public function index(Request $request): JsonResponse
    {
        $query = MoneyLedger::query()->leftJoin('users as u', 'u.id', '=', 'm.owner_id');
        MoneyLedger::filter($query, $request->only(['kind', 'source', 'from', 'to']));
        if (in_array($request->query('status'), self::STATUSES, true)) {
            $query->where('m.status', $request->query('status'));
        }
        if ($like = MoneyLedger::like($request->query('q'))) {
            $query->where(function ($q) use ($like) {
                foreach (['m.title', 'm.party', 'm.reference', 'u.name', 'u.email'] as $column) {
                    $q->orWhereRaw("lower(coalesce({$column}, '')) like ? escape '!'", [$like]);
                }
            });
        }

        $sum = fn (string $column, array $kinds, array $statuses) => (int) (clone $query)->whereIn('m.kind', $kinds)->whereIn('m.status', $statuses)->sum("m.{$column}");
        $totals = [
            // A sale that was refunded later still came in; the refund is counted as money out.
            'received' => $sum('gross', ['sale', 'charge'], ['paid', 'refunded', 'refund_due']),
            'paid_out' => $sum('gross', ['payout'], ['sent']),
            'refunded' => $sum('gross', ['refund'], ['refunded']),
            'rezlify' => $sum('rezlify', ['sale', 'charge'], ['paid']),
        ];

        $page = $query->select(['m.*', 'u.name as owner_name', 'u.email as owner_email'])
            ->orderByDesc('m.happened_at')->orderBy('m.source')->orderBy('m.reference')->paginate(25);

        return response()->json([
            'data' => collect($page->items())->map(fn ($r) => [
                'kind' => $r->kind,
                'source' => $r->source,
                'title' => $r->title,
                'party' => $r->party,
                'reference' => $r->reference,
                'gross' => (int) $r->gross,
                'rezlify' => (int) $r->rezlify,
                'provider_fee' => (int) $r->provider_fee,
                'share' => (int) $r->share,
                'status' => $r->status,
                'at' => MoneyLedger::iso($r->happened_at),
                'owner' => ['id' => $r->owner_id, 'name' => $r->owner_name, 'email' => $r->owner_email],
            ])->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'totals' => $totals],
        ]);
    }
}
