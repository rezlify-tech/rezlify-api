<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\ListingStatus;
use App\Enums\ReportStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\Listing;
use App\Models\ModerationLog;
use App\Models\Order;
use App\Models\Report;
use App\Models\User;
use App\Services\Moderation\UserModeration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Staff view of people on Rezlify: find someone, see their history, suspend or reinstate them.
 * Admins can also make someone a moderator or admin.
 */
class UserController extends Controller
{
    public function __construct(private UserModeration $moderation) {}

    /** GET /api/admin/users?q=&filter=all|suspended|verified|unverified_email|staff&page= */
    public function index(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('q'));
        $digits = ltrim(preg_replace('/\D/', '', $term), '0'); // phone numbers are stored as +234…
        $filter = (string) $request->query('filter', 'all');

        $users = User::query()
            ->with('staffRole')
            ->withCount([
                'listings as live_ads_count' => fn ($q) => $q->where('status', ListingStatus::Active),
                'purchases as purchases_count',
                'sales as sales_count',
            ])
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w
                ->whereLike('name', "%{$term}%")
                ->orWhereLike('email', "%{$term}%")
                ->when(strlen($digits) >= 6, fn ($p) => $p->orWhereLike('phone', "%{$digits}%"))
                ->orWhere('id', $term)))
            ->when($filter === 'suspended', fn ($q) => $q->whereIn('status', [UserStatus::Suspended, UserStatus::Banned]))
            ->when($filter === 'verified', fn ($q) => $q->whereNotNull('verified_at'))
            ->when($filter === 'unverified_email', fn ($q) => $q->whereNull('email_verified_at'))
            ->when($filter === 'staff', fn ($q) => $q->whereIn('role', [UserRole::Moderator, UserRole::Admin]))
            ->latest()
            ->paginate(25)
            ->withQueryString();

        // Open reports against each person on this page, in one query.
        $ids = collect($users->items())->pluck('id');
        $reports = Report::query()
            ->where('reportable_type', 'user')
            ->whereIn('reportable_id', $ids)
            ->whereIn('status', [ReportStatus::Open, ReportStatus::Reviewing])
            ->selectRaw('reportable_id, COUNT(*) AS total')
            ->groupBy('reportable_id')
            ->pluck('total', 'reportable_id');

        return response()->json([
            'data' => collect($users->items())->map(fn (User $u) => $this->row($u) + [
                'openReports' => (int) ($reports[$u->id] ?? 0),
            ]),
            'meta' => ['current_page' => $users->currentPage(), 'last_page' => $users->lastPage(), 'total' => $users->total()],
        ]);
    }

    /** GET /api/admin/users/{id} : everything staff need to judge an account. */
    public function show(string $id): JsonResponse
    {
        $user = User::withTrashed()
            ->with(['state', 'city', 'identityVerification', 'defaultPayoutAccount', 'staffRole'])
            ->withCount([
                'listings as live_ads_count' => fn ($q) => $q->where('status', ListingStatus::Active),
                'purchases as purchases_count',
                'sales as sales_count',
            ])
            ->findOrFail($id);

        $ads = Listing::withTrashed()->with('coverPhoto')->where('user_id', $user->id)->latest()->limit(12)->get()
            ->map(fn (Listing $l) => [
                'id' => $l->id,
                'slug' => $l->slug,
                'title' => $l->title,
                'price' => $l->price,
                'status' => $l->trashed() ? 'deleted' : $l->status->value,
                'photoUrl' => $l->coverPhoto?->url,
                'createdAt' => $l->created_at->toIso8601String(),
            ]);

        $orders = Order::query()
            ->with('listing:id,title')
            ->where(fn ($q) => $q->where('buyer_id', $user->id)->orWhere('seller_id', $user->id))
            ->latest()->limit(10)->get()
            ->map(fn (Order $o) => [
                'id' => $o->id,
                'reference' => $o->reference,
                'role' => $o->seller_id === $user->id ? 'selling' : 'buying',
                'status' => $o->status->value,
                'amount' => $o->item_amount,
                'title' => $o->withSize($o->listing?->title),
                'createdAt' => $o->created_at->toIso8601String(),
            ]);

        $reports = Report::query()
            ->with('reporter:id,name')
            ->where('reportable_type', 'user')->where('reportable_id', $user->id)
            ->latest('id')->limit(10)->get()
            ->map(fn (Report $r) => [
                'reason' => $r->reason->label(),
                'details' => $r->details,
                'status' => $r->status->value,
                'by' => $r->reporter?->name,
                'at' => $r->created_at->toIso8601String(),
            ]);

        $history = ModerationLog::query()
            ->with('moderator:id,name')
            ->where('subject_type', 'user')->where('subject_id', $user->id)
            ->latest('id')->limit(20)->get()
            ->map(fn (ModerationLog $m) => [
                'action' => $m->action,
                'reason' => $m->reason,
                'by' => $m->moderator?->name ?? 'System',
                'at' => $m->created_at->toIso8601String(),
            ]);

        $idv = $user->identityVerification;
        $bank = $user->defaultPayoutAccount;

        return response()->json([
            'data' => $this->row($user) + [
                'bio' => $user->bio,
                'location' => trim(($user->city?->name ?? '').', '.($user->state?->name ?? ''), ', ') ?: null,
                'googleLinked' => $user->google_id !== null,
                'deleted' => $user->trashed(),
                'identity' => $idv ? [
                    'type' => strtoupper((string) $idv->type),
                    'nameOnRecord' => $idv->name_on_record,
                    'idLast4' => $idv->id_last4,
                    'verifiedAt' => $idv->verified_at?->toIso8601String(),
                ] : null,
                'bank' => $bank ? [
                    'bankName' => $bank->bank_name,
                    'accountName' => $bank->account_name,
                    'last4' => substr((string) $bank->getAttributes()['account_number'], -4),
                ] : null,
                'ads' => $ads,
                'orders' => $orders,
                'reports' => $reports,
                'history' => $history,
            ],
        ]);
    }

    /** POST /api/admin/users/{id}/suspend { note } */
    public function suspend(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'min:3', 'max:1000']], ['note.required' => 'Say why, for the record (they see it too).']);
        $this->moderation->suspend(User::findOrFail($id), $request->user(), $data['note']);

        return $this->show($id);
    }

    /** POST /api/admin/users/{id}/reinstate { note, restore_ads } */
    public function reinstate(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'note' => ['required', 'string', 'min:3', 'max:1000'],
            'restore_ads' => ['boolean'],
        ], ['note.required' => 'Add a short note for the record.']);

        $restored = $this->moderation->reinstate(User::findOrFail($id), $request->user(), $data['note'], (bool) ($data['restore_ads'] ?? true));

        $response = $this->show($id);

        return $response->setData(array_merge($response->getData(true), ['restoredAds' => $restored]));
    }

    /** POST /api/admin/users/{id}/role { role } (admins only) */
    public function role(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['role' => ['required', Rule::enum(UserRole::class)]]);
        $this->moderation->setRole(User::findOrFail($id), $request->user(), UserRole::from($data['role']));

        return $this->show($id);
    }

    private function row(User $u): array
    {
        $a = $u->getAttributes();

        return [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'phone' => $u->phone,
            'avatarUrl' => $u->avatar_url,
            'role' => $u->role->value,
            'staffRole' => $u->relationLoaded('staffRole') && $u->staffRole ? ['id' => $u->staffRole->id, 'name' => $u->staffRole->name] : null,
            'status' => $u->status->value,
            'isVerified' => $u->verified_at !== null,
            'emailVerified' => $u->email_verified_at !== null,
            'ratingAvg' => (float) $u->rating_avg,
            'ratingCount' => (int) $u->rating_count,
            'liveAds' => (int) ($a['live_ads_count'] ?? 0),
            'purchases' => (int) ($a['purchases_count'] ?? 0),
            'sales' => (int) ($a['sales_count'] ?? 0),
            'lastSeenAt' => $u->last_seen_at?->toIso8601String(),
            'createdAt' => $u->created_at?->toIso8601String(),
        ];
    }
}
