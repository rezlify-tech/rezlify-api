<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\SiteRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Custom website requests for staff.
 *
 *   GET   /api/admin/site-requests?status=new|contacted|quoted|won|lost|open|all&q=
 *   PATCH /api/admin/site-requests/{id}  { status?, notes? }
 */
class SiteRequestController extends Controller
{
    private const WITH = ['user', 'shop', 'handler'];

    public function index(Request $request): JsonResponse
    {
        $status = $request->query('status', 'open');
        $term = trim((string) $request->query('q', ''));

        $requests = SiteRequest::query()->with(self::WITH)
            ->when($status === 'open', fn ($q) => $q->whereIn('status', ['new', 'contacted', 'quoted']))
            ->when(array_key_exists($status, SiteRequest::STATUSES), fn ($q) => $q->where('status', $status))
            ->when($term !== '', function ($q) use ($term) {
                $like = '%'.addcslashes(mb_strtolower($term), '%_\\').'%';
                $q->where(fn ($w) => $w->whereRaw('lower(name) like ?', [$like])
                    ->orWhereRaw('lower(email) like ?', [$like])
                    ->orWhereRaw('lower(coalesce(business_name, \'\')) like ?', [$like])
                    ->orWhere('phone', 'like', $like));
            })
            ->latest()
            ->paginate(30)
            ->withQueryString();

        $counts = SiteRequest::query()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return response()->json([
            'data' => collect($requests->items())->map(fn ($r) => $r->present(forStaff: true))->values(),
            'meta' => ['currentPage' => $requests->currentPage(), 'lastPage' => $requests->lastPage(), 'total' => $requests->total()],
            'counts' => collect(SiteRequest::STATUSES)->map(fn ($label, $key) => (int) ($counts[$key] ?? 0)),
            'statuses' => collect(SiteRequest::STATUSES)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $siteRequest = SiteRequest::with(self::WITH)->findOrFail($id);
        $data = $request->validate([
            'status' => ['sometimes', 'string', 'in:'.implode(',', array_keys(SiteRequest::STATUSES))],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ]);

        if (isset($data['status']) && $data['status'] !== $siteRequest->status) {
            $siteRequest->status = $data['status'];
            $siteRequest->status_changed_at = now();
        }
        if (array_key_exists('notes', $data)) {
            $siteRequest->notes = $data['notes'] !== null && trim($data['notes']) !== '' ? trim($data['notes']) : null;
        }
        $siteRequest->handled_by = $request->user()->id;
        $siteRequest->save();

        return response()->json([
            'data' => $siteRequest->fresh(self::WITH)->present(forStaff: true),
            'message' => 'Saved.',
        ]);
    }
}
