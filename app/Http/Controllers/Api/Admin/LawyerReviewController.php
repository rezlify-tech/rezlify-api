<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\LawyerPayment;
use App\Models\LawyerProfile;
use App\Support\AppSettings;
use App\Support\Emails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Admin: lawyers.
 *
 *   GET  /api/admin/lawyers?status=pending|approved|rejected|payments
 *   GET  /api/admin/lawyers/{id}/certificate        the call-to-bar certificate (private)
 *   POST /api/admin/lawyers/{id}/approve            details confirmed: Verified lawyer badge
 *   POST /api/admin/lawyers/{id}/reject  { reason }
 *   POST /api/admin/lawyers/{id}/payment/confirm { months?, amount_naira? }   list them (money.confirm)
 *   POST /api/admin/lawyers/{id}/payment/decline { reason }                   (money.confirm)
 */
class LawyerReviewController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $status = in_array($request->query('status'), ['pending', 'approved', 'rejected', 'payments'], true) ? $request->query('status') : 'pending';

        $query = LawyerProfile::query()->with(['shop.user', 'shop.city', 'shop.state', 'pendingPayment', 'payments', 'reviewer:id,name']);
        $query = $status === 'payments'
            ? $query->whereHas('pendingPayment')->oldest('updated_at')
            : $query->where('status', $status)->{$status === 'pending' ? 'oldest' : 'latest'}('updated_at');

        $page = $query->paginate(20)->withQueryString();

        return response()->json([
            'data' => collect($page->items())->map(fn (LawyerProfile $p) => $this->present($p))->values(),
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'lastPage' => $page->lastPage(), 'status' => $status],
            'counts' => [
                'pending' => LawyerProfile::where('status', LawyerProfile::PENDING)->count(),
                'payments' => LawyerPayment::where('status', LawyerPayment::REQUESTED)->count(),
            ],
        ]);
    }

    public function certificate(int $id): StreamedResponse
    {
        $p = LawyerProfile::findOrFail($id);
        abort_unless($p->certificate_path && Storage::disk('local')->exists($p->certificate_path), 404);

        return Storage::disk('local')->response($p->certificate_path, "call-to-bar-{$p->id}.".pathinfo($p->certificate_path, PATHINFO_EXTENSION), [
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $p = LawyerProfile::with('shop.user')->findOrFail($id);
        abort_unless($p->status === LawyerProfile::PENDING, 409, 'This has already been decided.');

        $p->forceFill(['status' => LawyerProfile::APPROVED, 'reason' => null, 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()])->save();
        Emails::lawyerApproved($p);

        return response()->json(['data' => $this->present($p->fresh(['shop.user', 'shop.city', 'shop.state', 'pendingPayment', 'payments'])), 'message' => 'Approved. They have been asked to pay to be listed.']);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:300']], [
            'reason.min' => 'Give a little more detail, so they know what to fix.',
        ]);
        $p = LawyerProfile::with('shop.user')->findOrFail($id);
        abort_unless($p->status === LawyerProfile::PENDING, 409, 'This has already been decided.');

        $p->forceFill(['status' => LawyerProfile::REJECTED, 'reason' => trim($data['reason']), 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()])->save();
        Emails::lawyerRejected($p);

        return response()->json(['data' => $this->present($p->fresh(['shop.user', 'shop.city', 'shop.state', 'pendingPayment', 'payments'])), 'message' => 'Turned down. They have been told why.']);
    }

    public function confirmPayment(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'months' => ['sometimes', 'integer', 'min:1', 'max:24'],
            'amount_naira' => ['sometimes', 'integer', 'min:0', 'max:10000000'],
        ]);
        $p = LawyerProfile::with('shop.user')->findOrFail($id);
        abort_unless($p->status === LawyerProfile::APPROVED, 409, 'Confirm their lawyer details first.');

        DB::transaction(function () use ($p, $data, $request) {
            $months = (int) ($data['months'] ?? AppSettings::get('lawyer_period_months'));
            // A new period starts today, or straight after the current one if it hasn't ended.
            $from = $p->listed_until && $p->listed_until->isFuture() ? $p->listed_until->copy() : now('Africa/Lagos')->startOfDay();
            $until = $from->copy()->addMonthsNoOverflow($months);

            $payment = $p->pendingPayment()->first() ?? tap(new LawyerPayment([
                'status' => LawyerPayment::REQUESTED,
                'amount_naira' => (int) AppSettings::get('lawyer_fee_naira'),
                'months' => $months,
            ]), fn ($n) => $n->lawyer_profile_id = $p->id);

            $payment->forceFill([
                'status' => LawyerPayment::CONFIRMED,
                'months' => $months,
                'amount_naira' => (int) ($data['amount_naira'] ?? $payment->amount_naira),
                'period_ends_on' => $until->toDateString(),
                'decided_by' => $request->user()->id,
                'decided_at' => now(),
            ])->save();

            $p->forceFill(['listed_until' => $until->toDateString(), 'reminded_at' => null])->save();
        });

        Emails::lawyerListed($p->fresh('shop.user'));

        return response()->json([
            'data' => $this->present($p->fresh(['shop.user', 'shop.city', 'shop.state', 'pendingPayment', 'payments'])),
            'message' => 'Listed until '.$p->fresh()->listed_until->format('j M Y').". They've been emailed.",
        ]);
    }

    public function declinePayment(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:300']], [
            'reason.min' => 'Give a little more detail, so they know what to do.',
        ]);
        $p = LawyerProfile::with('shop.user')->findOrFail($id);
        $payment = $p->pendingPayment()->first();
        abort_unless($payment, 409, 'There is no payment waiting to be confirmed.');

        $payment->forceFill(['status' => LawyerPayment::DECLINED, 'note' => trim($data['reason']), 'decided_by' => $request->user()->id, 'decided_at' => now()])->save();
        Emails::lawyerPaymentDeclined($p, trim($data['reason']));

        return response()->json(['data' => $this->present($p->fresh(['shop.user', 'shop.city', 'shop.state', 'pendingPayment', 'payments'])), 'message' => "Declined. They've been told why."]);
    }

    private function present(LawyerProfile $p): array
    {
        $shop = $p->shop;
        $pay = $p->pendingPayment;

        return [
            'id' => $p->id,
            'status' => $p->status,
            'reason' => $p->reason,
            'enrolmentNumber' => $p->enrolment_number,
            'callYear' => $p->call_year,
            'nbaBranch' => $p->nba_branch,
            'firm' => $p->firm,
            'practiceAreas' => array_values($p->practice_areas ?? []),
            'languages' => array_values($p->languages ?? []),
            'consults' => array_values($p->consults ?? []),
            'contactPhone' => $p->contact_phone,
            'contactEmail' => $p->contact_email,
            'hasCertificate' => (bool) $p->certificate_path,
            'listedUntil' => $p->listed_until?->toDateString(),
            'listed' => $p->isListed(),
            'reference' => $p->paymentReference(),
            'submittedAt' => $p->updated_at->toIso8601String(),
            'reviewedAt' => $p->reviewed_at?->toIso8601String(),
            'reviewedBy' => $p->reviewer?->name,
            'pendingPayment' => $pay ? [
                'requestedAt' => $pay->created_at->toIso8601String(),
                'amountNaira' => $pay->amount_naira,
                'months' => $pay->months,
                'payerName' => $pay->payer_name,
                'note' => $pay->note,
            ] : null,
            'paid' => $p->payments->where('status', LawyerPayment::CONFIRMED)->take(5)->map(fn ($x) => [
                'at' => $x->decided_at?->toIso8601String(),
                'amountNaira' => $x->amount_naira,
                'until' => $x->period_ends_on?->toDateString(),
            ])->values(),
            'business' => [
                'id' => $shop->id,
                'slug' => $shop->slug,
                'name' => $shop->name,
                'status' => $shop->status->value,
                'place' => trim(($shop->city?->name ?? '').', '.($shop->state?->name ?? ''), ', '),
                'owner' => ['id' => $shop->user?->id, 'name' => $shop->user?->name, 'email' => $shop->user?->email, 'isVerified' => (bool) $shop->user?->isVerified()],
            ],
        ];
    }
}
