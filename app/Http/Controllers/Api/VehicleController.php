<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Listing;
use App\Models\VehicleItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VehicleController extends Controller
{
    /** GET /api/vehicles/lists: what sellers pick from and buyers search by. */
    public function lists(): JsonResponse
    {
        $all = VehicleItem::query()->orderBy('sort')->orderBy('name')->get(['id', 'list', 'parent_id', 'name']);
        $children = $all->whereNotNull('parent_id')->groupBy('parent_id');
        $data = [];
        foreach (VehicleItem::LISTS as $list) {
            $data[$list] = $all->where('list', $list)->whereNull('parent_id')->map(fn (VehicleItem $item) => [
                'name' => $item->name,
                'children' => ($children->get($item->id) ?? collect())->pluck('name')->values(),
            ])->values();
        }

        return response()->json(['data' => $data]);
    }

    /** GET /api/listings/{id}/phone: the number the seller chose to show, to a signed-in person. */
    public function phone(Request $request, string $id): JsonResponse
    {
        $listing = Listing::query()->find($id);
        abort_unless($listing && $listing->isActive() && $listing->contact_phone, 404, 'No number to show.');
        $seller = $listing->user;
        $me = $request->user();
        abort_if($seller && ($me->hasBlocked($seller) || $seller->hasBlocked($me)), 403, "You can't see this number.");

        return response()->json(['data' => ['phone' => $listing->contact_phone]]);
    }
}
