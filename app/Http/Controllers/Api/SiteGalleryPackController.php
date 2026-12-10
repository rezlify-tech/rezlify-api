<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SiteGallery;
use App\Models\SiteGalleryPurchase;
use App\Services\Payments\GalleryPackPayments;
use App\Services\Payments\PaymentUnavailable;
use App\Services\Payments\Paystack;
use App\Support\AppSettings;
use App\Support\GalleryPacks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** More room for a client project: see the packs, pay for one on Paystack, and confirm it on the way back. */
class SiteGalleryPackController extends Controller
{
    /** GET /api/me/site/gallery-packs */
    public function index(): JsonResponse
    {
        return response()->json(['data' => [
            'packs' => GalleryPacks::all(),
            'free_photos' => GalleryPacks::freePhotos(),
            'months' => (int) AppSettings::get('gallery_pack_months'),
            'enabled' => Paystack::enabled(),
        ]]);
    }

    /** POST /api/me/site/galleries/{id}/packs { pack }: starts the payment; the person goes to the returned url to pay. */
    public function buy(Request $request, int $id, GalleryPackPayments $payments): JsonResponse
    {
        $gallery = SiteGallery::where('user_id', $request->user()->id)->whereKey($id)->firstOrFail();
        $data = $request->validate(['pack' => ['required', 'string', 'max:20']]);

        $pack = GalleryPacks::find($data['pack']);
        if (! $pack) {
            throw ValidationException::withMessages(['pack' => 'Choose one of the packs.']);
        }

        if (! Paystack::enabled()) {
            return response()->json(['message' => 'Online payments are not switched on yet. Please try again later.'], 503);
        }

        try {
            $started = $payments->start($request->user(), $gallery, $pack);
        } catch (PaymentUnavailable $e) {
            report($e);

            return response()->json(['message' => 'We could not reach the payment service. Please try again in a moment.'], 503);
        }

        return response()->json(['data' => ['url' => $started['url'], 'reference' => $started['purchase']->reference]], 201);
    }

    /** POST /api/me/site/gallery-packs/{reference}/check: the person is back from paying; confirm it with Paystack. */
    public function check(Request $request, string $reference, GalleryPackPayments $payments): JsonResponse
    {
        $purchase = SiteGalleryPurchase::where('user_id', $request->user()->id)->where('reference', $reference)->firstOrFail();
        $purchase = $payments->sync($purchase);
        $gallery = $purchase->gallery()->with('photos', 'site')->first();

        return response()->json(['data' => [
            'status' => $purchase->status,
            'paid' => $purchase->status === SiteGalleryPurchase::PAID,
            'gallery' => $gallery?->present(true),
        ]]);
    }
}
