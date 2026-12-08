<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Models\Site;
use App\Models\SiteOrder;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The owner's website orders.
 *
 *   GET   /api/me/site/orders?status=new|confirmed|completed|cancelled
 *   GET   /api/me/site/orders/{id}
 *   PATCH /api/me/site/orders/{id}   { status }    new → confirmed → completed, or cancelled (puts the stock back)
 */
class SiteOrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $site = $this->mySite($request);
        $request->validate(['status' => ['sometimes', Rule::in(array_keys(SiteOrder::NEXT))]]);

        $orders = $site->orders()->visibleToOwner()->with('items')
            ->when($request->query('status'), fn ($query, $status) => $query->where('status', $status))
            ->paginate(20);

        return response()->json([
            'data' => $orders->getCollection()->map(fn (SiteOrder $order) => $order->present(owner: true))->values(),
            'meta' => ['page' => $orders->currentPage(), 'last_page' => $orders->lastPage(), 'total' => $orders->total()],
            'counts' => $site->orders()->visibleToOwner()->reorder()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status'),
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $order = $this->mySite($request)->orders()->visibleToOwner()->with('items')->whereKey($id)->firstOrFail();

        return response()->json(['data' => $order->present(owner: true)]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $order = $this->mySite($request)->orders()->visibleToOwner()->with('items')->whereKey($id)->firstOrFail();
        $data = $request->validate(['status' => ['required', Rule::in(array_keys(SiteOrder::NEXT))]]);

        try {
            $order->moveTo($data['status']);
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['status' => $e->getMessage()]);
        }

        return response()->json(['data' => $order->fresh('items')->present(owner: true)]);
    }

    private function mySite(Request $request): Site
    {
        $shop = Shop::query()->where('user_id', $request->user()->id)->first();
        abort_unless($shop, 404, 'Set up your business page first.');
        abort_unless($shop->site, 404, 'Start your website first.');

        return $shop->site;
    }
}
