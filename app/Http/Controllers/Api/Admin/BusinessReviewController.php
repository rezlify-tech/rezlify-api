<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\ListingStatus;
use App\Enums\ShopStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Listing;
use App\Models\Shop;
use App\Models\ShopChange;
use App\Models\ShopRenewal;
use App\Support\AppSettings;
use App\Support\BusinessSubscription;
use App\Support\Emails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Staff review of business account requests (moderators and admins):
 *   GET  /api/admin/businesses?status=pending|active|rejected|suspended&q=
 *   GET  /api/admin/businesses/{id}/cac-document   the private CAC certificate
 *   POST /api/admin/businesses/{id}/approve        { cac_verified? }
 *   POST /api/admin/businesses/{id}/reject         { reason }
 *   POST /api/admin/businesses/{id}/suspend        { reason }
 *   POST /api/admin/businesses/{id}/reinstate
 *   POST /api/admin/businesses/{id}/cac            { verified }   give or remove the CAC badge
 *   POST /api/admin/businesses/{id}/renew          { months?, amount_naira? }  admins only: payment received
 *   POST /api/admin/businesses/{id}/renewal/decline { reason }     admins only: payment not found
 *   POST /api/admin/businesses/{id}/services/approve           an approved business's added services look right
 *   POST /api/admin/businesses/{id}/services/reject { reason }
 * status=renewals lists businesses that say they've paid and are waiting for us to confirm;
 * status=services lists approved businesses that asked to add services (become artisans too);
 * status=changes lists approved businesses with edits waiting (name, address, trades, storefront, CAC):
 *   POST /api/admin/businesses/{id}/changes/approve
 *   POST /api/admin/businesses/{id}/changes/reject  { reason }
 */
class BusinessReviewController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $status = (string) $request->query('status', 'pending');
        if (! in_array($status, [...array_column(ShopStatus::cases(), 'value'), 'renewals', 'services', 'changes'], true)) {
            $status = 'pending';
        }
        $renewals = $status === 'renewals';
        // Approved businesses that asked to add services (become artisans too).
        $services = $status === 'services';
        // Approved businesses that edited things staff check first (name, address, trades…).
        $changes = $status === 'changes';
        $term = trim((string) $request->query('q'));

        $shops = Shop::query()
            ->with(['photos', 'state', 'city', 'renewals', 'pendingChange', 'user' => fn ($q) => $q->withCount([
                'listings as live_ads_count' => fn ($l) => $l->where('status', ListingStatus::Active),
            ])])
            ->when(
                $renewals || $services || $changes,
                fn ($q) => match (true) {
                    $renewals => $q->whereHas('renewals', fn ($r) => $r->where('status', ShopRenewal::REQUESTED)),
                    $services => $q->where('status', ShopStatus::Active)->where('services_status', Shop::SERVICES_PENDING),
                    default => $q->where('status', ShopStatus::Active)->whereHas('changes', fn ($c) => $c->where('status', ShopChange::PENDING)),
                },
                fn ($q) => $q->where('status', $status),
            )
            ->when($term !== '', fn ($q) => $q->where(function ($w) use ($term) {
                $like = '%'.mb_strtolower($term).'%';
                $w->whereRaw('lower(name) like ?', [$like])
                    ->orWhereRaw('lower(address) like ?', [$like])
                    ->orWhereHas('user', fn ($u) => $u->whereRaw('lower(name) like ? or lower(email) like ?', [$like, $like]));
            }))
            // Oldest request first, so nobody waits too long; others newest first.
            ->when(
                in_array($status, ['pending', 'renewals', 'services', 'changes'], true),
                fn ($q) => $q->orderBy($services ? 'services_submitted_at' : 'submitted_at'),
                fn ($q) => $q->latest('updated_at'),
            )
            ->paginate(20);

        $counts = Shop::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return response()->json([
            'data' => $shops->getCollection()->map(fn (Shop $s) => $this->present($s))->values(),
            'meta' => [
                'current_page' => $shops->currentPage(),
                'last_page' => $shops->lastPage(),
                'total' => $shops->total(),
                'counts' => collect(ShopStatus::cases())->mapWithKeys(fn ($c) => [$c->value => (int) ($counts[$c->value] ?? 0)])
                    ->put('renewals', ShopRenewal::where('status', ShopRenewal::REQUESTED)->distinct('shop_id')->count('shop_id'))
                    ->put('services', Shop::where('status', ShopStatus::Active)->where('services_status', Shop::SERVICES_PENDING)->count())
                    ->put('changes', Shop::where('status', ShopStatus::Active)->whereHas('changes', fn ($c) => $c->where('status', ShopChange::PENDING))->count()),
            ],
        ]);
    }

    /** The CAC certificate on file, or with ?pending=1 the new one waiting in a change. */
    public function cacDocument(Request $request, int $id): StreamedResponse
    {
        $shop = Shop::findOrFail($id);
        $path = $request->boolean('pending')
            ? ($shop->pendingChange?->changes['cac']['document_path'] ?? null)
            : $shop->cac_document_path;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, 'cac-'.$shop->slug.'.'.pathinfo($path, PATHINFO_EXTENSION), [
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['cac_verified' => ['sometimes', 'boolean']]);
        $shop = Shop::with('user')->findOrFail($id);
        abort_unless($shop->status === ShopStatus::Pending, 409, 'Only requests waiting for review can be approved.');

        $trialMonths = (int) AppSettings::get('business_trial_months');

        DB::transaction(function () use ($shop, $request, $data, $trialMonths) {
            $shop->status = ShopStatus::Active;
            $shop->rejection_reason = null;
            $shop->approved_at = now();
            $shop->business_verified_at = now();
            $shop->reviewed_by = $request->user()->id;
            // The free months start now (and only the first time; a re-approval keeps the date).
            // While business accounts are free, there's no end date: the free months start when
            // an admin turns paid business accounts on (see SettingsController).
            if (AppSettings::subscriptionsOn()) {
                $shop->subscription_ends_at ??= now()->addMonths($trialMonths);
            }
            if (($data['cac_verified'] ?? false) && $shop->cac_document_path) {
                $shop->cac_verified_at = now();
            }
            // An artisan's services were checked along with the business.
            if ($shop->trade !== null && $shop->services_status === Shop::SERVICES_PENDING) {
                $shop->services_status = Shop::SERVICES_ACTIVE;
                $shop->services_approved_at = now();
            }
            $shop->save();

            // Their existing ads now belong to the business.
            Listing::where('user_id', $shop->user_id)->whereNull('shop_id')->update(['shop_id' => $shop->id]);
        });

        Emails::businessApproved($shop->fresh(['user']));

        return response()->json(['data' => $this->present($shop->fresh(['photos', 'state', 'city', 'user'])), 'message' => "{$shop->name} is now a business account."]);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']], [
            'reason.required' => 'Tell them why, so they can fix it and apply again.',
            'reason.min' => 'Give a little more detail, so they know what to fix.',
        ]);
        $shop = Shop::with('user')->findOrFail($id);
        abort_unless($shop->status === ShopStatus::Pending, 409, 'Only requests waiting for review can be rejected.');

        $shop->forceFill([
            'status' => ShopStatus::Rejected,
            'rejection_reason' => trim($data['reason']),
            'reviewed_by' => $request->user()->id,
        ])->save();

        Emails::businessRejected($shop);

        return response()->json(['data' => $this->present($shop->fresh(['photos', 'state', 'city', 'user'])), 'message' => 'Request rejected. They\'ve been told why.']);
    }

    public function suspend(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']]);
        $shop = Shop::with('user')->findOrFail($id);
        abort_unless($shop->status === ShopStatus::Active, 409, 'Only active business accounts can be suspended.');

        $shop->forceFill([
            'status' => ShopStatus::Suspended,
            'rejection_reason' => trim($data['reason']),
            'reviewed_by' => $request->user()->id,
        ])->save();

        Emails::businessSuspended($shop);

        return response()->json(['data' => $this->present($shop->fresh(['photos', 'state', 'city', 'user'])), 'message' => 'Business suspended.']);
    }

    public function reinstate(Request $request, int $id): JsonResponse
    {
        $shop = Shop::findOrFail($id);
        abort_unless($shop->status === ShopStatus::Suspended, 409, 'Only suspended business accounts can be reinstated.');

        $shop->forceFill(['status' => ShopStatus::Active, 'rejection_reason' => null, 'reviewed_by' => $request->user()->id])->save();

        return response()->json(['data' => $this->present($shop->fresh(['photos', 'state', 'city', 'user'])), 'message' => 'Business reinstated.']);
    }

    public function cac(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['verified' => ['required', 'boolean']]);
        $shop = Shop::findOrFail($id);
        abort_unless($shop->cac_document_path, 422, 'This business has no CAC certificate to check.');

        $shop->forceFill(['cac_verified_at' => $data['verified'] ? now() : null])->save();

        return response()->json(['data' => $this->present($shop->fresh(['photos', 'state', 'city', 'user']))]);
    }

    /** Payment received: add a renewal period (or the months the admin chose). */
    public function renew(Request $request, int $id): JsonResponse
    {
        abort_unless($request->user()->role === UserRole::Admin, 403, 'Only admins can confirm payments.');
        $data = $request->validate([
            'months' => ['sometimes', 'integer', 'min:1', 'max:24'],
            'amount_naira' => ['sometimes', 'integer', 'min:0', 'max:10000000'],
        ]);
        $shop = Shop::findOrFail($id);
        abort_unless($shop->status === ShopStatus::Active, 409, 'Only approved business accounts can be renewed.');

        $shop = BusinessSubscription::renew($shop, $request->user(), $data['months'] ?? null, $data['amount_naira'] ?? null);

        return response()->json([
            'data' => $this->present($shop->load(['photos', 'state', 'city', 'renewals'])),
            'message' => "Renewed until {$shop->subscription_ends_at->format('j M Y')}. They've been emailed.",
        ]);
    }

    /** We couldn't find their transfer: tell them why. */
    public function declineRenewal(Request $request, int $id): JsonResponse
    {
        abort_unless($request->user()->role === UserRole::Admin, 403, 'Only admins can decline payments.');
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:300']], [
            'reason.min' => 'Give a little more detail, so they know what to do.',
        ]);
        $shop = Shop::with('user')->findOrFail($id);
        $renewal = $shop->renewals()->where('status', ShopRenewal::REQUESTED)->first();
        abort_unless($renewal, 409, 'There is no payment waiting to be confirmed.');

        $renewal->forceFill([
            'status' => ShopRenewal::DECLINED,
            'note' => trim($data['reason']),
            'decided_by' => $request->user()->id,
            'decided_at' => now(),
        ])->save();

        Emails::businessRenewalDeclined($shop, trim($data['reason']));

        return response()->json([
            'data' => $this->present($shop->fresh(['photos', 'state', 'city', 'user', 'renewals'])),
            'message' => "Declined. They've been told why.",
        ]);
    }

    /** An approved business's added services look right: they now show among artisans. */
    public function approveServices(Request $request, int $id): JsonResponse
    {
        $shop = Shop::with('user')->findOrFail($id);
        abort_unless($shop->trade !== null && $shop->services_status === Shop::SERVICES_PENDING, 409, 'There are no services waiting for review here.');

        $shop->forceFill([
            'services_status' => Shop::SERVICES_ACTIVE,
            'services_reason' => null,
            'services_approved_at' => now(),
            'reviewed_by' => $request->user()->id,
        ])->save();
        Emails::businessServicesApproved($shop);

        return response()->json(['data' => $this->present($shop->fresh(['photos', 'state', 'city', 'user'])), 'message' => "{$shop->name} now shows among artisans."]);
    }

    public function rejectServices(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']], [
            'reason.required' => 'Tell them why, so they can fix it and try again.',
            'reason.min' => 'Give a little more detail, so they know what to fix.',
        ]);
        $shop = Shop::with('user')->findOrFail($id);
        abort_unless($shop->trade !== null && $shop->services_status === Shop::SERVICES_PENDING, 409, 'There are no services waiting for review here.');

        $shop->forceFill([
            'services_status' => Shop::SERVICES_REJECTED,
            'services_reason' => trim($data['reason']),
            'reviewed_by' => $request->user()->id,
        ])->save();
        Emails::businessServicesRejected($shop);

        return response()->json(['data' => $this->present($shop->fresh(['photos', 'state', 'city', 'user'])), 'message' => "Services not approved. They've been told why."]);
    }

    /** Edits to an approved business look right: put them live. */
    public function approveChanges(Request $request, int $id): JsonResponse
    {
        $shop = Shop::with(['user', 'photos', 'city', 'state', 'pendingChange'])->findOrFail($id);
        $change = $shop->pendingChange;
        abort_unless($change, 409, 'There are no changes waiting for review here.');

        $labels = collect($change->describe($shop))->pluck('label')->all();
        try {
            DB::transaction(function () use ($shop, $change, $request) {
                $change->apply($shop);
                $change->forceFill(['status' => ShopChange::APPROVED, 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()])->save();
            });
        } catch (\RuntimeException $e) {
            abort(422, $e->getMessage());
        }
        Emails::businessChangesApproved($shop->fresh(['user']), $labels);

        return response()->json(['data' => $this->present($shop->fresh(['photos', 'state', 'city', 'user', 'pendingChange'])), 'message' => "{$shop->name}'s changes are live."]);
    }

    public function rejectChanges(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']], [
            'reason.required' => 'Tell them why, so they can fix it and try again.',
            'reason.min' => 'Give a little more detail, so they know what to fix.',
        ]);
        $shop = Shop::with(['user', 'photos', 'city', 'state', 'pendingChange'])->findOrFail($id);
        $change = $shop->pendingChange;
        abort_unless($change, 409, 'There are no changes waiting for review here.');

        $labels = collect($change->describe($shop))->pluck('label')->all();
        $change->discardFiles();
        $change->forceFill([
            'status' => ShopChange::REJECTED,
            'reason' => trim($data['reason']),
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
        ])->save();
        Emails::businessChangesRejected($shop, $labels, $change->reason);

        return response()->json(['data' => $this->present($shop->fresh(['photos', 'state', 'city', 'user', 'pendingChange'])), 'message' => "Changes not approved. They've been told why."]);
    }

    private function present(Shop $s): array
    {
        $owner = $s->user;

        return [
            'id' => $s->id,
            'slug' => $s->slug,
            'name' => $s->name,
            'status' => $s->status->value,
            'reason' => $s->rejection_reason,
            'kind' => $s->kind,
            'artisan' => $s->artisanDetails(),
            'servicesStatus' => $s->services_status,
            'servicesReason' => $s->services_reason,
            'servicesSubmittedAt' => $s->services_submitted_at?->toIso8601String(),
            // Edits waiting for staff: old and new side by side.
            'pendingChanges' => $s->relationLoaded('pendingChange') && $s->pendingChange ? [
                'submittedAt' => $s->pendingChange->submitted_at?->toIso8601String(),
                'items' => $s->pendingChange->describe($s),
            ] : null,
            'description' => $s->description,
            'categories' => $s->categories ?? [],
            'location' => trim(($s->city?->name ?? '').', '.($s->state?->name ?? ''), ', '),
            'address' => $s->address,
            'landmark' => $s->landmark,
            'latitude' => $s->latitude,
            'longitude' => $s->longitude,
            'openingHours' => $s->opening_hours,
            'cacNumber' => $s->cac_number,
            'hasCacDocument' => (bool) $s->cac_document_path,
            'cacVerified' => $s->cac_verified_at !== null,
            'photos' => $s->photos->map(fn ($p) => [
                'id' => $p->id,
                'url' => $p->url(),
                'isCover' => $p->is_cover,
                'isStorefront' => $p->is_storefront,
            ])->values(),
            'owner' => $owner ? [
                'id' => $owner->id,
                'name' => $owner->name,
                'email' => $owner->email,
                'joinedAt' => $owner->created_at?->toIso8601String(),
                'isVerified' => $owner->verified_at !== null,
                'liveAds' => (int) ($owner->live_ads_count ?? 0),
            ] : null,
            'submittedAt' => $s->submitted_at?->toIso8601String(),
            'approvedAt' => $s->approved_at?->toIso8601String(),
            'subscriptionEndsAt' => $s->subscription_ends_at?->toIso8601String(),
            'subscription' => BusinessSubscription::present($s),
        ];
    }
}
