<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\ListingStatus;
use App\Http\Controllers\Controller;
use App\Models\Listing;
use App\Models\SponsorPackage;
use App\Models\SponsorPayment;
use App\Services\Payments\SponsorPayments;
use App\Support\AppSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Staff set the packages, see which ads are sponsored, give free days and stop them. */
class SponsorController extends Controller
{
    public function index(): JsonResponse
    {
        $listings = Listing::query()->with('user')->where('boosted_until', '>', now())->orderBy('boosted_until')->limit(200)->get();
        $paid = SponsorPayment::query()->whereIn('listing_id', $listings->modelKeys())->where('status', SponsorPayment::PAID)
            ->get()->groupBy('listing_id')->map(fn ($rows) => intdiv((int) $rows->sum('amount'), 100));

        return response()->json(['data' => [
            'on' => AppSettings::get('sponsor_ads') === 'on',
            'packages' => SponsorPackage::query()->orderBy('days')->get()->map->row()->values(),
            'ads' => $listings->map(fn (Listing $l) => [
                'id' => $l->id,
                'slug' => $l->slug,
                'title' => $l->title,
                'seller' => $l->user?->name,
                'status' => $l->status->value,
                'until' => $l->boosted_until->toIso8601String(),
                'reach' => $l->sponsor_reach ?: 'nation',
                'paid' => $paid[$l->id] ?? 0,
            ])->values(),
        ]]);
    }

    public function storePackage(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        abort_if(SponsorPackage::count() >= 12, 422, 'That is enough packages. Delete one first.');
        $this->unused($data['days']);
        $package = SponsorPackage::create(['days' => $data['days'], 'price' => $data['price'] * 100, 'is_active' => true]);

        return response()->json(['data' => $package->row()], 201);
    }

    public function updatePackage(Request $request, int $id): JsonResponse
    {
        $package = SponsorPackage::query()->findOrFail($id);
        $data = $this->validated($request, true);
        if (isset($data['days'])) {
            $this->unused($data['days'], $package->id);
        }
        $package->update(array_filter([
            'days' => $data['days'] ?? null,
            'price' => isset($data['price']) ? $data['price'] * 100 : null,
            'is_active' => $data['active'] ?? null,
        ], fn ($v) => $v !== null));

        return response()->json(['data' => $package->row()]);
    }

    public function destroyPackage(int $id): JsonResponse
    {
        SponsorPackage::query()->findOrFail($id)->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    /** POST /api/admin/sponsored: free days for one ad, given by its link. */
    public function give(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ad' => ['required', 'string', 'max:500'],
            'days' => ['required', 'integer', 'min:1', 'max:365'],
            'reach' => ['sometimes', 'in:town,state,nation'],
        ], ['ad.required' => 'Paste the ad link.', 'days.required' => 'Type the number of days.']);
        $path = rtrim((string) Str::before(Str::before(trim($data['ad']), '?'), '#'), '/');
        $id = strtolower(substr($path, -26));
        $listing = preg_match('/^[0-9a-z]{26}$/', $id) ? Listing::query()->find($id) : null;
        if ($listing === null || $listing->status !== ListingStatus::Active) {
            throw ValidationException::withMessages(['ad' => 'No live ad was found at that link.']);
        }
        SponsorPayment::create([
            'listing_id' => $listing->id, 'user_id' => $listing->user_id, 'title' => Str::limit((string) $listing->title, 150, ''),
            'days' => $data['days'], 'amount' => 0, 'reference' => 'SF-'.Str::upper(Str::random(12)),
            'status' => SponsorPayment::PAID, 'paid_at' => now(), 'reach' => $data['reach'] ?? 'nation',
        ]);
        SponsorPayments::addDays($listing, (int) $data['days'], $data['reach'] ?? 'nation');

        return response()->json(['data' => ['until' => $listing->boosted_until->toIso8601String()]]);
    }

    /** DELETE /api/admin/sponsored/{id}: stop sponsoring this ad now. No money moves. */
    public function stop(string $id): JsonResponse
    {
        $listing = Listing::query()->findOrFail($id);
        $listing->timestamps = false;
        $listing->forceFill(['boosted_until' => null])->save();

        return response()->json(['data' => ['stopped' => true]]);
    }

    /** One price for each number of days. */
    private function unused(int $days, ?int $except = null): void
    {
        if (SponsorPackage::query()->where('days', $days)->when($except, fn ($q) => $q->whereKeyNot($except))->exists()) {
            throw ValidationException::withMessages(['days' => "There is already a {$days}-day package."]);
        }
    }

    private function validated(Request $request, bool $partial = false): array
    {
        $need = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'days' => [$need, 'integer', 'min:1', 'max:365'],
            'price' => [$need, 'integer', 'min:50', 'max:1000000'],
            'active' => ['sometimes', 'boolean'],
        ], ['price.min' => 'The price must be at least ₦50.', 'days.required' => 'Type the number of days.', 'price.required' => 'Type the price.']);
    }
}
