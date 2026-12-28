<?php

namespace App\Services\Payments;

use App\Models\Listing;
use App\Models\PropertyFeePayment;
use App\Models\User;
use App\Services\Listings\ListingCreator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The fee to post a property, through Paystack. A notice is never trusted on its own:
 * we ask Paystack before the ad is published.
 */
class PropertyFeePayments
{
    public function __construct(private Paystack $paystack, private ListingCreator $creator) {}

    /**
     * @return array{payment: PropertyFeePayment, url: string, access_code: string}
     *
     * @throws PaymentUnavailable
     */
    public function start(User $user, Listing $listing): array
    {
        $payment = PropertyFeePayment::create([
            'listing_id' => $listing->id,
            'user_id' => $user->id,
            'title' => Str::limit((string) $listing->title, 150, ''),
            'amount' => (int) $listing->fee_due,
            'reference' => 'PR-'.Str::upper(Str::random(12)),
            'status' => PropertyFeePayment::PENDING,
        ]);
        $callback = rtrim((string) config('rezlify.web_url'), '/').'/account/ads';

        try {
            $started = $this->paystack->initialize($payment->reference, $payment->amount, (string) $user->email, $callback, [
                'purpose' => 'property_fee',
                'listing' => $listing->id,
            ]);
        } catch (PaymentUnavailable $e) {
            $payment->delete();

            throw $e;
        }

        return ['payment' => $payment, 'url' => $started['url'], 'access_code' => basename((string) parse_url($started['url'], PHP_URL_PATH))];
    }

    /** Picks up a payment we haven't heard about yet, so nobody is asked to pay twice. */
    public function settle(Listing $listing): void
    {
        PropertyFeePayment::query()->where('listing_id', $listing->id)->where('status', PropertyFeePayment::PENDING)
            ->where('created_at', '>', now()->subDays(3))->latest('id')->limit(5)->get()
            ->each(fn (PropertyFeePayment $payment) => $this->sync($payment));

        $listing->refresh();
    }

    /** Safe to call any number of times. */
    public function sync(PropertyFeePayment $payment): void
    {
        if ($payment->status !== PropertyFeePayment::PENDING) {
            return;
        }

        $seen = $this->paystack->verify($payment->reference);
        if ($seen['status'] !== 'success' || $seen['currency'] !== 'NGN' || $seen['amount'] < $payment->amount) {
            return;
        }

        DB::transaction(function () use ($payment, $seen) {
            $locked = PropertyFeePayment::whereKey($payment->id)->lockForUpdate()->first();
            if (! $locked || $locked->status === PropertyFeePayment::PAID) {
                return;
            }
            $locked->forceFill(['status' => PropertyFeePayment::PAID, 'paid_at' => now(), 'fees' => (int) ($seen['fees'] ?? 0)])->save();
            $listing = $locked->listing_id !== null ? Listing::query()->whereKey($locked->listing_id)->lockForUpdate()->first() : null;
            if ($listing && $listing->fee_due !== null) {
                $this->creator->publish($listing);
            }
        });
    }
}
