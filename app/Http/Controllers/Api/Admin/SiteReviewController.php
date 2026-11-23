<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\SitePayment;
use App\Support\AppSettings;
use App\Support\Emails;
use App\Support\SiteNames;
use App\Support\SitePresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Staff: business webpages.
 *   GET  /api/admin/sites?status=review|payments|live|all
 *   POST /api/admin/sites/{id}/approve                    the submitted version goes live (if paid) or waits for payment
 *   POST /api/admin/sites/{id}/reject   { reason }        sent back; the live version (if any) stays
 *   POST /api/admin/sites/{id}/payment/confirm  { months?, amount_naira? }
 *   POST /api/admin/sites/{id}/payment/decline  { reason }
 *   POST /api/admin/sites/{id}/suspend  { reason }        taken down at once
 *   POST /api/admin/sites/{id}/reinstate
 *   POST /api/admin/sites/{id}/review-link               a 60-minute link to the version waiting for review
 */
class SiteReviewController extends Controller
{
    private const WITH = ['shop.user', 'shop.photos', 'pendingPayment', 'payments'];

    public function index(Request $request): JsonResponse
    {
        $status = in_array($request->query('status'), ['review', 'payments', 'live', 'all'], true) ? $request->query('status') : 'review';
        $today = now('Africa/Lagos')->toDateString();

        $query = Site::query()->with(self::WITH);
        $query = match ($status) {
            'review' => $query->where('review_status', Site::REVIEW_PENDING)->oldest('submitted_at'),
            'payments' => $query->whereHas('pendingPayment')->oldest('updated_at'),
            'live' => $query->whereNotNull('published_at')->where('paid_until', '>=', $today)->whereNull('suspended_at')->latest('published_at'),
            default => $query->latest('updated_at'),
        };
        $page = $query->paginate(20)->withQueryString();

        return response()->json([
            'data' => collect($page->items())->map(fn (Site $s) => SitePresenter::admin($s))->values(),
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'lastPage' => $page->lastPage(), 'status' => $status],
            'counts' => [
                'review' => Site::where('review_status', Site::REVIEW_PENDING)->count(),
                'payments' => SitePayment::where('status', SitePayment::REQUESTED)->count(),
            ],
        ]);
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        $site = Site::with(self::WITH)->findOrFail($id);
        abort_unless($site->review_status === Site::REVIEW_PENDING && $site->submitted !== null, 409, 'There is nothing waiting for review.');

        $wasPublished = $site->published !== null;
        DB::transaction(function () use ($site, $request, $wasPublished) {
            $changes = [
                'published' => $site->submitted,
                'submitted' => null,
                'review_status' => Site::REVIEW_NONE,
                'review_note' => null,
                'reviewed_at' => now(),
                'reviewed_by' => $request->user()->id,
                'published_at' => $site->published_at ?? now(),
            ];
            // A new address: the old one forwards for a while.
            if ($site->requested_name) {
                $changes += [
                    'previous_name' => $wasPublished ? $site->name : null,
                    'previous_name_until' => $wasPublished ? now()->addDays(SiteNames::FORWARD_DAYS) : null,
                    'name' => $site->requested_name,
                    'requested_name' => null,
                ];
            }
            $site->forceFill($changes)->save();
        });

        // Reload with the owner too (a plain refresh drops nested relations).
        $site = $site->fresh(self::WITH);
        Emails::siteApproved($site, $wasPublished);

        return response()->json([
            'data' => SitePresenter::admin($site->load(self::WITH)),
            'message' => $site->isLive() ? 'Approved. The changes are live.' : 'Approved. They\'ve been asked to pay to put it live.',
        ]);
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        $data = $this->reason($request);
        $site = Site::with(self::WITH)->findOrFail($id);
        abort_unless($site->review_status === Site::REVIEW_PENDING, 409, 'There is nothing waiting for review.');

        $site->forceFill([
            'submitted' => null,
            'review_status' => Site::REVIEW_REJECTED,
            'review_note' => $data['reason'],
            'reviewed_at' => now(),
            'reviewed_by' => $request->user()->id,
        ])->save();
        Emails::siteRejected($site);

        return response()->json(['data' => SitePresenter::admin($site->load(self::WITH)), 'message' => 'Sent back. They\'ve been told what to change.']);
    }

    public function confirmPayment(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'months' => ['sometimes', 'integer', 'min:1', 'max:24'],
            'amount_naira' => ['sometimes', 'integer', 'min:0', 'max:10000000'],
        ]);
        $site = Site::with(self::WITH)->findOrFail($id);
        abort_unless($site->published !== null, 409, 'Approve the page before confirming a payment.');

        DB::transaction(function () use ($site, $data, $request) {
            $months = (int) ($data['months'] ?? AppSettings::get('site_period_months'));
            // A new period starts today, or straight after the current one if it hasn't ended.
            $from = $site->isPaid() ? $site->paid_until->copy()->addDay() : now('Africa/Lagos')->startOfDay();
            $until = $from->copy()->addMonthsNoOverflow($months)->subDay();

            $payment = $site->pendingPayment()->first() ?? tap(new SitePayment([
                'status' => SitePayment::REQUESTED,
                'amount_naira' => (int) AppSettings::get('site_fee_naira'),
                'months' => $months,
            ]), fn ($p) => $p->site_id = $site->id);

            $payment->forceFill([
                'status' => SitePayment::CONFIRMED,
                'months' => $months,
                'amount_naira' => (int) ($data['amount_naira'] ?? $payment->amount_naira),
                'period_ends_on' => $until->toDateString(),
                'decided_by' => $request->user()->id,
                'decided_at' => now(),
            ])->save();

            $site->forceFill(['paid_until' => $until->toDateString(), 'reminded_at' => null])->save();
        });

        // Reload with the owner too (a plain refresh drops nested relations).
        $site = $site->fresh(self::WITH);
        Emails::sitePaid($site);

        return response()->json([
            'data' => SitePresenter::admin($site->load(self::WITH)),
            'message' => 'Live until '.$site->paid_until->format('j M Y').". They've been emailed.",
        ]);
    }

    public function declinePayment(Request $request, string $id): JsonResponse
    {
        $data = $this->reason($request);
        $site = Site::with(self::WITH)->findOrFail($id);
        $payment = $site->pendingPayment()->first();
        abort_unless($payment, 409, 'There is no payment waiting to be confirmed.');

        $payment->forceFill(['status' => SitePayment::DECLINED, 'note' => $data['reason'], 'decided_by' => $request->user()->id, 'decided_at' => now()])->save();
        Emails::sitePaymentDeclined($site, $data['reason']);

        return response()->json(['data' => SitePresenter::admin($site->load(self::WITH)), 'message' => "Declined. They've been told why."]);
    }

    public function suspend(Request $request, string $id): JsonResponse
    {
        $data = $this->reason($request);
        $site = Site::with(self::WITH)->findOrFail($id);
        $site->forceFill(['suspended_at' => now(), 'suspended_reason' => $data['reason']])->save();
        Emails::siteSuspended($site);

        return response()->json(['data' => SitePresenter::admin($site->load(self::WITH)), 'message' => 'Suspended. The page is down.']);
    }

    public function reinstate(string $id): JsonResponse
    {
        $site = Site::with(self::WITH)->findOrFail($id);
        $site->forceFill(['suspended_at' => null, 'suspended_reason' => null])->save();

        return response()->json(['data' => SitePresenter::admin($site->load(self::WITH)), 'message' => 'Reinstated.']);
    }

    /** Staff see the page exactly as it would look: the version waiting for review (or the live one). */
    public function reviewLink(string $id): JsonResponse
    {
        $site = Site::findOrFail($id);
        abort_unless($site->name, 409, 'This page has no address yet.');

        $site->forceFill(['review_token' => \Illuminate\Support\Str::random(48), 'review_token_expires_at' => now()->addMinutes(self::REVIEW_LINK_MINUTES)])->save();

        return response()->json([
            'url' => $site->url().'/?preview='.$site->review_token,
            'expiresAt' => $site->review_token_expires_at->toIso8601String(),
            'shows' => $site->submitted !== null ? 'submitted' : ($site->published !== null ? 'published' : 'draft'),
        ]);
    }

    public const REVIEW_LINK_MINUTES = 60;

    /** @return array{reason: string} */
    private function reason(Request $request): array
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:300']], [
            'reason.required' => 'Say why, so they know what to do.',
            'reason.min' => 'Give a little more detail, so they know what to do.',
        ]);

        return ['reason' => trim($data['reason'])];
    }
}
