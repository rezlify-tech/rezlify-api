<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Services\Bookings\BookingMoney;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Staff: problems customers reported on paid bookings. The money is held until staff decide.
 *   GET  /api/admin/bookings?status=disputed|held   held = paid and waiting (no problem reported)
 *   POST /api/admin/bookings/{id}/resolve   { outcome: refund|release|split, refund_naira?, note }
 */
class BookingDisputeController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $status = $request->query('status') === 'held' ? 'held' : 'disputed';

        $page = Booking::query()
            ->with(['shop.user', 'customer', 'dispute', 'photos'])
            ->where('status', $status === 'held' ? Booking::PAID : Booking::DISPUTED)
            ->orderBy('paid_at')
            ->paginate(20);

        return response()->json([
            'data' => collect($page->items())->map(fn (Booking $b) => [
                'id' => $b->id,
                'reference' => $b->reference,
                'status' => $b->status,
                'trade' => $b->tradeName(),
                'note' => $b->note,
                'details' => $b->details ?? [],
                'photos' => $b->photos->map(fn ($p) => $p->url())->values(),
                'artisan' => ['name' => $b->shop?->name, 'slug' => $b->shop?->slug, 'owner' => $b->shop?->user?->name, 'email' => $b->shop?->user?->email],
                'customer' => ['name' => $b->customer?->name, 'email' => $b->customer?->email],
                'invoice' => [
                    'items' => collect($b->invoice_items ?? [])->map(fn ($i) => ['label' => $i['label'], 'amount' => intdiv((int) $i['amount'], 100)])->values(),
                    'note' => $b->invoice_note,
                    'total' => intdiv((int) $b->invoice_total, 100),
                    'fee' => intdiv((int) $b->fee_amount, 100),
                    'held' => intdiv($b->customerTotal(), 100),
                ],
                'paidAt' => $b->paid_at?->toIso8601String(),
                'doneAt' => $b->done_at?->toIso8601String(),
                'dispute' => $b->dispute ? [
                    'reason' => $b->dispute->reasonLabel(),
                    'description' => $b->dispute->description,
                    'openedAt' => $b->dispute->created_at?->toIso8601String(),
                ] : null,
            ])->values(),
            'meta' => [
                'page' => $page->currentPage(),
                'lastPage' => $page->lastPage(),
                'counts' => [
                    'disputed' => Booking::where('status', Booking::DISPUTED)->count(),
                    'held' => Booking::where('status', Booking::PAID)->count(),
                ],
            ],
        ]);
    }

    public function resolve(Request $request, BookingMoney $money, string $id): JsonResponse
    {
        $data = $request->validate([
            'outcome' => ['required', 'in:refund,release,split'],
            'refund_naira' => ['required_if:outcome,split', 'nullable', 'integer', 'min:1'],
            'note' => ['required', 'string', 'min:10', 'max:1000'],
        ], [
            'note.required' => 'Explain the decision. Both sides see it.',
            'note.min' => 'Explain the decision in a little more detail.',
        ]);

        $booking = Booking::with(['shop.user', 'customer', 'dispute'])->findOrFail($id);
        $money->resolve($booking, $request->user(), $data['outcome'], (int) ($data['refund_naira'] ?? 0) * 100, $data['note']);

        return response()->json(['message' => match ($data['outcome']) {
            'refund' => 'Refunded to the customer.',
            'release' => 'Released to the artisan.',
            default => 'Split between the customer and the artisan.',
        }]);
    }
}
