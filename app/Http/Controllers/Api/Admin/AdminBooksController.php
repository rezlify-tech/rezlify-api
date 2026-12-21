<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\BookSale;
use App\Models\SermonBook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Staff can see every sermon book, published or not, and read it. Reading is only for support and checks.
 *
 *   GET /api/admin/books?status=all|published|unpublished&q=&page=
 *   GET /api/admin/books/{id}
 */
class AdminBooksController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $status = in_array($request->query('status'), ['published', 'unpublished'], true) ? (string) $request->query('status') : 'all';
        $term = trim((string) $request->query('q', ''));
        $like = '%'.addcslashes(mb_strtolower($term), '%_\\').'%';

        $page = SermonBook::query()
            ->with('user:id,name,email')
            ->when($status === 'published', fn ($q) => $q->whereNotNull('paid_at'))
            ->when($status === 'unpublished', fn ($q) => $q->whereNull('paid_at'))
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w
                ->whereRaw('lower(title) like ?', [$like])
                ->orWhereRaw('lower(author) like ?', [$like])
                ->orWhereHas('user', fn ($u) => $u->where(fn ($x) => $x->whereRaw('lower(name) like ?', [$like])->orWhereRaw('lower(email) like ?', [$like])))))
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        $paidSales = BookSale::query()
            ->whereIn('sermon_book_id', collect($page->items())->pluck('id'))
            ->where('status', BookSale::PAID)
            ->selectRaw('sermon_book_id, count(*) as n')
            ->groupBy('sermon_book_id')
            ->pluck('n', 'sermon_book_id');

        return response()->json([
            'data' => collect($page->items())->map(fn (SermonBook $b) => $this->row($b, (int) ($paidSales[$b->id] ?? 0)))->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                'counts' => [
                    'all' => SermonBook::query()->count(),
                    'published' => SermonBook::query()->whereNotNull('paid_at')->count(),
                    'unpublished' => SermonBook::query()->whereNull('paid_at')->count(),
                ],
            ],
        ]);
    }

    public function show(string $id): JsonResponse
    {
        $book = SermonBook::query()->with('user:id,name,email')->findOrFail((int) $id);
        $sales = BookSale::query()->where('sermon_book_id', $book->id)->where('status', BookSale::PAID);

        return response()->json(['data' => $this->row($book, (clone $sales)->count()) + [
            'chapters' => collect($book->chapters ?? [])->map(fn ($c) => [
                'id' => (string) ($c['id'] ?? ''),
                'title' => (string) ($c['title'] ?? ''),
                'body' => (string) ($c['body'] ?? ''),
            ])->values(),
            'back' => $book->back ?? [],
            'design' => $book->design,
            'sales_total' => (int) (clone $sales)->sum('amount'),
        ]]);
    }

    /** @return array<string, mixed> */
    private function row(SermonBook $b, int $sold): array
    {
        $chapters = $b->chapters ?? [];

        return [
            'id' => $b->id,
            'title' => $b->title,
            'subtitle' => $b->subtitle,
            'author' => $b->author,
            'owner' => ['id' => $b->user?->id, 'name' => $b->user?->name, 'email' => $b->user?->email],
            'published' => $b->paid_at !== null,
            'published_at' => $b->paid_at?->toIso8601String(),
            'words' => $b->words(),
            'chapter_count' => count($chapters),
            'shared' => (bool) $b->share_on && $b->paid_at !== null,
            'share_token' => $b->paid_at !== null ? $b->share_token : null,
            'for_sale' => $b->paid_at !== null && $b->sale_price !== null,
            'price' => $b->sale_price !== null ? (int) $b->sale_price : null,
            'sold' => $sold,
            'writing' => $b->ai_status,
            'created_at' => $b->created_at?->toIso8601String(),
            'updated_at' => $b->updated_at?->toIso8601String(),
        ];
    }
}
