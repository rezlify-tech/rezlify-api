<?php

namespace App\Services\Payments;

use App\Models\SiteGallery;
use App\Models\SiteGalleryPurchase;
use App\Models\User;
use App\Support\Emails;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Pays for more room in a client project. The money goes to Rezlify through Paystack's hosted checkout.
 * As with website orders, a notice is never trusted on its own: we ask Paystack before giving the room,
 * and only once, however many times the customer's page, the webhook or a retry asks.
 */
class GalleryPackPayments
{
    public function __construct(private Paystack $paystack) {}

    /**
     * Records the purchase and starts the payment. The customer is sent to the returned address to pay.
     *
     * @param  array{key: string, photos: int, price: int, months: int}  $pack
     * @return array{purchase: SiteGalleryPurchase, url: string}
     *
     * @throws PaymentUnavailable
     */
    public function start(User $user, SiteGallery $gallery, array $pack): array
    {
        $purchase = SiteGalleryPurchase::create([
            'user_id' => $user->id,
            'site_gallery_id' => $gallery->id,
            'pack_key' => $pack['key'],
            'photos' => $pack['photos'],
            'months' => $pack['months'],
            'amount' => $pack['price'] * 100,
            'reference' => 'GP-'.Str::upper(Str::random(12)),
            'status' => SiteGalleryPurchase::PENDING,
        ]);

        $callback = rtrim((string) config('rezlify.web_url'), '/').'/account/website/galleries?pack='.$purchase->reference;

        try {
            $started = $this->paystack->initialize($purchase->reference, $purchase->amount, (string) $user->email, $callback, [
                'purpose' => 'gallery_pack',
                'gallery_id' => $gallery->id,
                'pack' => $pack['key'],
            ]);
        } catch (PaymentUnavailable $e) {
            $purchase->delete();

            throw $e;
        }

        return ['purchase' => $purchase, 'url' => $started['url']];
    }

    /** Asks Paystack about a purchase still waiting and gives the room if the money arrived. Safe to call any number of times. */
    public function sync(SiteGalleryPurchase $purchase): SiteGalleryPurchase
    {
        if ($purchase->status !== SiteGalleryPurchase::PENDING) {
            return $purchase;
        }

        $seen = $this->paystack->verify($purchase->reference);
        if ($seen['status'] === 'success' && $seen['currency'] === 'NGN' && $seen['amount'] >= $purchase->amount) {
            $this->settle($purchase, (int) ($seen['fees'] ?? 0));
        }

        return $purchase->fresh();
    }

    /**
     * Marks it paid and gives the project its room, exactly once.
     * Buying again while a pack still runs adds the months on to the end of it, and the project keeps the larger size.
     */
    public function settle(SiteGalleryPurchase $purchase, int $fees = 0): void
    {
        $settled = null;

        DB::transaction(function () use ($purchase, $fees, &$settled) {
            $locked = SiteGalleryPurchase::whereKey($purchase->id)->lockForUpdate()->first();
            if (! $locked || $locked->status === SiteGalleryPurchase::PAID) {
                return;
            }

            $gallery = $locked->site_gallery_id ? SiteGallery::whereKey($locked->site_gallery_id)->lockForUpdate()->first() : null;

            $now = now();
            $from = ($gallery?->limit_expires_at && $gallery->limit_expires_at->isFuture()) ? $gallery->limit_expires_at->copy() : $now->copy();
            $until = $from->addMonthsNoOverflow($locked->months);

            $locked->forceFill(['status' => SiteGalleryPurchase::PAID, 'paid_at' => $now, 'valid_until' => $until, 'fees' => $fees])->save();

            if ($gallery) {
                $gallery->forceFill([
                    'photo_limit' => max($gallery->effectiveLimit(), $locked->photos),
                    'limit_expires_at' => $until,
                ])->save();
            }

            $settled = $locked;
        });

        // The receipt goes once, only for the call that really gave the room.
        if ($settled) {
            Emails::galleryPackReceipt($settled->fresh());
        }
    }
}
