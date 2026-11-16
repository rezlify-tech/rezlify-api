<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\ListingStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\ModerationListingResource;
use App\Models\Listing;
use App\Models\ModerationLog;
use App\Support\Emails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

/**
 * The moderation queue: approve or reject ads waiting for review,
 * and take down live ads that break the rules.
 */
class ListingModerationController extends Controller
{
    /** Ready-made reasons, so sellers get clear, consistent messages. */
    public const REASONS = [
        'contact_info' => 'Please remove phone numbers, emails and social handles. Buyers contact you through Rezlify chat.',
        'off_platform_payment' => 'Ads may not ask buyers to pay outside Rezlify.',
        'prohibited_item' => 'This item is not allowed on Rezlify.',
        'fake_or_replica' => 'Fake, replica or "master copy" items are not allowed.',
        'misleading' => 'The title, photos or price don\'t match the item. Please make them accurate.',
        'poor_photos' => 'Please add clear photos of the actual item.',
        'wrong_category' => 'Please post this in the right category.',
        'duplicate' => 'You already have an ad for this item.',
    ];

    private const QUEUES = [
        'pending' => [ListingStatus::PendingReview],
        'live' => [ListingStatus::Active],
        'rejected' => [ListingStatus::Rejected],
        'removed' => [ListingStatus::Removed],
    ];

    /** GET /api/admin/listings?queue=pending|live|rejected|removed&flagged=1&q= */
    public function index(Request $request): AnonymousResourceCollection
    {
        $queue = array_key_exists($request->query('queue'), self::QUEUES) ? $request->query('queue') : 'pending';
        $term = trim((string) $request->query('q'));

        $listings = Listing::query()
            ->with([...Listing::SUMMARY_RELATIONS, 'photos', 'reviewer'])
            ->with(['user' => fn ($q) => $q
                ->with('defaultPayoutAccount')
                ->withCount(['listings', 'listings as rejected_listings_count' => fn ($l) => $l->where('status', ListingStatus::Rejected)])])
            ->withCount('photos')
            ->whereIn('status', self::QUEUES[$queue])
            ->when($request->boolean('flagged'), fn ($q) => $q->whereNotNull('risk_flags'))
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w
                ->whereLike('title', "%{$term}%")
                ->orWhereHas('user', fn ($u) => $u->whereLike('email', "%{$term}%")->orWhereLike('name', "%{$term}%"))))
            // Oldest first for the queue (fair to sellers); newest first for everything else.
            ->orderBy('created_at', $queue === 'pending' ? 'asc' : 'desc')
            ->paginate(20)
            ->withQueryString();

        $counts = Listing::query()
            ->toBase()
            ->whereNull('deleted_at')
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return ModerationListingResource::collection($listings)->additional([
            'counts' => [
                'pending' => (int) ($counts[ListingStatus::PendingReview->value] ?? 0),
                'live' => (int) ($counts[ListingStatus::Active->value] ?? 0),
                'rejected' => (int) ($counts[ListingStatus::Rejected->value] ?? 0),
                'removed' => (int) ($counts[ListingStatus::Removed->value] ?? 0),
            ],
            'reasons' => collect(self::REASONS)->map(fn ($text, $code) => ['code' => $code, 'text' => $text])->values(),
        ]);
    }

    /** POST /api/admin/listings/{id}/approve */
    public function approve(Request $request, string $id): JsonResponse
    {
        $listing = $this->find($id, [ListingStatus::PendingReview, ListingStatus::Rejected, ListingStatus::Removed]);

        DB::transaction(function () use ($request, $listing) {
            $listing->approve($request->user());
            ModerationLog::record($request->user(), 'listing', $listing->id, 'approved', null, ['flags' => $listing->risk_flags]);
        });

        Emails::listingApproved($listing);

        return response()->json(['message' => 'Approved. The ad is live.', 'status' => $listing->status->value]);
    }

    /** POST /api/admin/listings/{id}/reject  { reason_code?, reason? } */
    public function reject(Request $request, string $id): JsonResponse
    {
        $listing = $this->find($id, [ListingStatus::PendingReview]);
        $reason = $this->reason($request);

        DB::transaction(function () use ($request, $listing, $reason) {
            $listing->reject($request->user(), $reason);
            ModerationLog::record($request->user(), 'listing', $listing->id, 'rejected', $reason, ['flags' => $listing->risk_flags]);
        });

        Emails::listingRejected($listing, $reason);

        return response()->json(['message' => 'Rejected. The seller will see the reason.', 'status' => $listing->status->value]);
    }

    /** POST /api/admin/listings/{id}/remove  { reason_code?, reason? }: take down a live, paused or sold ad. */
    public function remove(Request $request, string $id): JsonResponse
    {
        $listing = $this->find($id, [ListingStatus::Active, ListingStatus::Paused, ListingStatus::Sold]);
        $reason = $this->reason($request);

        DB::transaction(function () use ($request, $listing, $reason) {
            $listing->takeDown($request->user(), $reason);
            ModerationLog::record($request->user(), 'listing', $listing->id, 'removed', $reason);
        });

        Emails::listingRemoved($listing, $reason);

        return response()->json(['message' => 'Taken down.', 'status' => $listing->status->value]);
    }

    /** GET /api/admin/listings/{id}/history */
    public function history(string $id): JsonResponse
    {
        $logs = ModerationLog::query()
            ->with('moderator:id,name')
            ->where('subject_type', 'listing')
            ->where('subject_id', $id)
            ->latest('id')
            ->get()
            ->map(fn (ModerationLog $log) => [
                'action' => $log->action,
                'reason' => $log->reason,
                'moderator' => $log->moderator?->name,
                'at' => $log->created_at->toIso8601String(),
            ]);

        return response()->json(['data' => $logs]);
    }

    private function find(string $id, array $allowed): Listing
    {
        $listing = Listing::findOrFail($id);

        if (! in_array($listing->status, $allowed, true)) {
            abort(422, 'This ad has already been handled. Refresh the list.');
        }

        return $listing;
    }

    /** A ready-made reason, a custom one, or both (ready-made first). */
    private function reason(Request $request): string
    {
        $data = $request->validate([
            'reason_code' => ['nullable', 'string', 'in:'.implode(',', array_keys(self::REASONS))],
            'reason' => ['nullable', 'string', 'max:500', 'required_without:reason_code'],
        ], [
            'reason.required_without' => 'Pick a reason or write one, so the seller knows what to fix.',
        ]);

        return trim(implode(' ', array_filter([
            isset($data['reason_code']) ? self::REASONS[$data['reason_code']] : null,
            $data['reason'] ?? null,
        ])));
    }
}
