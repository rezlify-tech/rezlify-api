<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\BookSale;
use App\Models\BookSalePayout;
use App\Models\SermonBook;
use App\Models\SermonBookPurchase;
use App\Support\AppSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Staff view of book money. Paystack confirms everything by itself, so there is nothing to approve: staff see who paid to
 * publish a book, what readers bought, what Rezlify earned, and what is held for or owed to authors. Amounts are in kobo.
 *
 *   GET /api/admin/book-payments?view=publishing&filter=all|paid|pending&q=&page=
 *   GET /api/admin/book-payments?view=sales&filter=all|paid|holding|paidout|refunded|pending&q=&page=
 */
class BookPaymentsController extends Controller
{
    private const SALE_FILTERS = ['all', 'paid', 'holding', 'paidout', 'refunded', 'pending'];

    public function index(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('q', ''));

        return response()->json($request->query('view') === 'sales' ? $this->sales($request, $term) : $this->publishing($request, $term));
    }

    private function like(string $term): string
    {
        return '%'.addcslashes(mb_strtolower($term), '%_\\').'%';
    }

    /** @return array<string, mixed> */
    private function publishing(Request $request, string $term): array
    {
        $filter = in_array($request->query('filter'), ['paid', 'pending'], true) ? (string) $request->query('filter') : 'all';
        $like = $this->like($term);

        $page = SermonBookPurchase::query()
            ->with(['user:id,name,email', 'book:id,title'])
            ->when($filter !== 'all', fn ($q) => $q->where('status', $filter))
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w
                ->whereHas('user', fn ($u) => $u->whereRaw('lower(name) like ? or lower(email) like ?', [$like, $like]))
                ->orWhereHas('book', fn ($b) => $b->whereRaw('lower(title) like ?', [$like]))))
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        $counts = SermonBookPurchase::query()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
        $paid = SermonBookPurchase::query()->where('status', SermonBookPurchase::PAID);

        return [
            'data' => collect($page->items())->map(fn (SermonBookPurchase $p) => [
                'id' => $p->id,
                'status' => $p->status,
                'amount' => (int) $p->amount,
                'fees' => (int) $p->fees,
                'book' => $p->book?->title ?? 'Deleted book',
                'owner' => ['name' => $p->user?->name, 'email' => $p->user?->email],
                'reference' => $p->getAttributes()['reference'] ?? null,
                'paid_at' => $p->paid_at?->toIso8601String(),
                'created_at' => $p->created_at?->toIso8601String(),
            ])->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                'counts' => ['all' => (int) $counts->sum(), 'paid' => (int) ($counts['paid'] ?? 0), 'pending' => (int) ($counts['pending'] ?? 0)],
                'price' => SermonBook::priceNaira(),
                'revenue_total' => (int) (clone $paid)->sum('amount'),
                'revenue_30_days' => (int) (clone $paid)->where('paid_at', '>=', now()->subDays(30))->sum('amount'),
                'fees_total' => (int) (clone $paid)->sum('fees'),
            ],
        ];
    }

    private function narrow(Builder $q, string $filter): Builder
    {
        return match ($filter) {
            'paid' => $q->where('status', BookSale::PAID),
            'holding' => $q->where('status', BookSale::PAID)->whereNull('refunded_at')->where('release_at', '>', now())->whereDoesntHave('payout'),
            'paidout' => $q->whereHas('payout', fn ($p) => $p->where('status', BookSalePayout::SUCCESSFUL)),
            'refunded' => $q->whereNotNull('refunded_at'),
            'pending' => $q->where('status', '!=', BookSale::PAID),
            default => $q,
        };
    }

    /** @return array<string, mixed> */
    private function sales(Request $request, string $term): array
    {
        $filter = in_array($request->query('filter'), self::SALE_FILTERS, true) ? (string) $request->query('filter') : 'all';
        $like = $this->like($term);

        $page = $this->narrow(BookSale::query(), $filter)
            ->with(['book:id,title', 'author:id,name,email', 'payout'])
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w
                ->whereRaw('lower(buyer_name) like ?', [$like])
                ->orWhereRaw('lower(buyer_email) like ?', [$like])
                ->orWhereRaw('lower(reference) like ?', [$like])
                ->orWhereHas('author', fn ($u) => $u->whereRaw('lower(name) like ? or lower(email) like ?', [$like, $like]))
                ->orWhereHas('book', fn ($b) => $b->whereRaw('lower(title) like ?', [$like]))))
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        $counts = [];
        foreach (self::SALE_FILTERS as $f) {
            $counts[$f] = $this->narrow(BookSale::query(), $f)->count();
        }

        $live = fn () => BookSale::query()->where('status', BookSale::PAID)->whereNull('refunded_at');

        return [
            'data' => collect($page->items())->map(fn (BookSale $s) => [
                'id' => $s->id,
                'status' => $s->status,
                'amount' => (int) $s->amount,
                'rezlify_fee' => (int) $s->rezlify_fee,
                'provider_fee' => (int) $s->provider_fee,
                'author_amount' => (int) $s->author_amount,
                'book' => $s->book?->title ?? 'Deleted book',
                'author' => ['name' => $s->author?->name, 'email' => $s->author?->email],
                'buyer' => ['name' => $s->buyer_name, 'email' => $s->buyer_email],
                'reference' => $s->reference,
                'payout' => $s->payout?->status,
                'paid_at' => $s->paid_at?->toIso8601String(),
                'release_at' => $s->release_at?->toIso8601String(),
                'refunded_at' => $s->refunded_at?->toIso8601String(),
                'created_at' => $s->created_at?->toIso8601String(),
            ])->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                'counts' => $counts,
                'fee_percent' => (float) AppSettings::get('book_sale_fee_percent'),
                'sales_total' => (int) $live()->sum('amount'),
                'sales_30_days' => (int) $live()->where('paid_at', '>=', now()->subDays(30))->sum('amount'),
                'rezlify_fees_total' => (int) $live()->sum('rezlify_fee'),
                'owed_to_authors' => (int) $live()->whereDoesntHave('payout', fn ($p) => $p->where('status', BookSalePayout::SUCCESSFUL))->sum('author_amount'),
            ],
        ];
    }
}
