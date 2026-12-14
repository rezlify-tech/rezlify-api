<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\SitePublishPayment;
use App\Support\PublishingAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Staff view of paid website publishing. Paystack confirms payments by itself (the webhook), so there is nothing to
 * approve here: staff see who has paid, whose time is ending and which websites are paused.
 *
 *   GET /api/admin/website-publishing?view=sites&filter=all|live|ending|grace|unpaid|paused&q=&page=
 *   GET /api/admin/website-publishing?view=payments&filter=all|paid|pending&q=&page=
 */
class SitePublishingController extends Controller
{
    private const FILTERS = ['all', 'live', 'ending', 'grace', 'unpaid', 'paused'];

    public function index(Request $request): JsonResponse
    {
        $view = $request->query('view') === 'payments' ? 'payments' : 'sites';
        $term = trim((string) $request->query('q', ''));

        return response()->json($view === 'payments' ? $this->payments($request, $term) : $this->sites($request, $term));
    }

    /** Websites owned by accounts that pay: the ones that are live, or that were switched off because time ran out. */
    private function base(): Builder
    {
        return Site::query()
            ->whereHas('user', fn ($u) => $u->where('publishing_free', false))
            ->where(fn ($q) => $q->whereNotNull('published_at')->orWhere('suspended_reason', 'expired'));
    }

    private function narrow(Builder $q, string $filter): Builder
    {
        $today = now()->startOfDay();
        $soon = now()->addDays(PublishingAccess::SOON_DAYS)->startOfDay();
        $notPaused = fn (Builder $w) => $w->where(fn ($x) => $x->whereNull('suspended_at')->orWhere('suspended_reason', '!=', 'expired'));

        return match ($filter) {
            'paused' => $q->whereNotNull('suspended_at')->where('suspended_reason', 'expired'),
            'unpaid' => $notPaused($q)->whereNull('paid_until'),
            'grace' => $notPaused($q)->whereNotNull('paid_until')->whereDate('paid_until', '<', $today),
            'ending' => $notPaused($q)->whereDate('paid_until', '>=', $today)->whereDate('paid_until', '<=', $soon),
            'live' => $notPaused($q)->whereDate('paid_until', '>', $soon),
            default => $q,
        };
    }

    /** @return array<string, mixed> */
    private function sites(Request $request, string $term): array
    {
        $filter = in_array($request->query('filter'), self::FILTERS, true) ? (string) $request->query('filter') : 'all';

        $page = $this->narrow($this->base(), $filter)
            ->with('user:id,name,email')
            ->when($term !== '', function ($q) use ($term) {
                $like = '%'.addcslashes(mb_strtolower($term), '%_\\').'%';
                $q->where(fn ($w) => $w->whereRaw('lower(title) like ?', [$like])
                    ->orWhereRaw('lower(name) like ?', [$like])
                    ->orWhereHas('user', fn ($u) => $u->whereRaw('lower(name) like ? or lower(email) like ?', [$like, $like])));
            })
            // Soonest to run out first; websites with no date at the top, they need attention.
            ->orderByRaw('paid_until is not null')
            ->orderBy('paid_until')
            ->orderBy('id')
            ->paginate(20)
            ->withQueryString();

        $counts = [];
        foreach (self::FILTERS as $f) {
            $counts[$f] = $this->narrow($this->base(), $f)->count();
        }

        return [
            'data' => collect($page->items())->map(fn (Site $s) => [
                'id' => $s->id,
                'title' => $s->title,
                'name' => $s->name,
                'owner' => ['name' => $s->user?->name, 'email' => $s->user?->email],
                'state' => PublishingAccess::state($s, $s->user),
                'paid_until' => $s->paid_until?->toDateString(),
                'days_left' => $s->paid_until ? (int) now()->startOfDay()->diffInDays($s->paid_until->copy()->startOfDay(), false) : null,
            ])->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'counts' => $counts] + $this->summary(),
        ];
    }

    /** @return array<string, mixed> */
    private function payments(Request $request, string $term): array
    {
        $filter = in_array($request->query('filter'), ['paid', 'pending'], true) ? (string) $request->query('filter') : 'all';

        $page = SitePublishPayment::query()
            ->with('user:id,name,email')
            ->when($filter !== 'all', fn ($q) => $q->where('status', $filter))
            ->when($term !== '', function ($q) use ($term) {
                $like = '%'.addcslashes(mb_strtolower($term), '%_\\').'%';
                $q->where(fn ($w) => $w->whereRaw('lower(reference) like ?', [$like])
                    ->orWhereHas('user', fn ($u) => $u->whereRaw('lower(name) like ? or lower(email) like ?', [$like, $like])));
            })
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        $titles = Site::query()->whereIn('id', collect($page->items())->flatMap(fn ($p) => $p->site_ids)->unique()->all())->pluck('title', 'id');

        $counts = SitePublishPayment::query()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return [
            'data' => collect($page->items())->map(fn (SitePublishPayment $p) => [
                'id' => $p->id,
                'reference' => $p->reference,
                'status' => $p->status,
                'amount' => $p->amount,
                'fees' => $p->fees,
                'months' => $p->months,
                'owner' => ['name' => $p->user?->name, 'email' => $p->user?->email],
                'sites' => collect($p->site_ids)->map(fn ($id) => $titles[$id] ?? 'Deleted website')->values(),
                'paid_at' => $p->paid_at?->toIso8601String(),
                'created_at' => $p->created_at?->toIso8601String(),
            ])->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                'counts' => ['all' => (int) $counts->sum(), 'paid' => (int) ($counts['paid'] ?? 0), 'pending' => (int) ($counts['pending'] ?? 0)],
            ] + $this->summary(),
        ];
    }

    /** @return array<string, mixed> */
    private function summary(): array
    {
        $paid = SitePublishPayment::query()->where('status', SitePublishPayment::PAID);

        return [
            'charging' => PublishingAccess::charging(),
            'price' => PublishingAccess::priceNaira(),
            'revenue_total' => (int) (clone $paid)->sum('amount'),
            'revenue_30_days' => (int) (clone $paid)->where('paid_at', '>=', now()->subDays(30))->sum('amount'),
            'fees_total' => (int) (clone $paid)->sum('fees'),
        ];
    }
}
