<?php

namespace App\Services\Payments;

use App\Models\EventPage;
use App\Models\FlyerMarkPayment;
use App\Models\User;
use App\Support\AppSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Payment to remove "Made with Rezlify", through Paystack. As with other purchases, a notice is never trusted
 * on its own: we ask Paystack before marking the event.
 */
class FlyerMarkPayments
{
    public function __construct(private Paystack $paystack) {}

    /** What it costs in naira, or 0 when it is not on sale. */
    public static function price(): int
    {
        return Paystack::enabled() ? (int) AppSettings::get('flyer_mark_price_naira') : 0;
    }

    /**
     * @return array{payment: FlyerMarkPayment, url: string, access_code: string}
     *
     * @throws PaymentUnavailable
     */
    public function start(User $user, EventPage $event): array
    {
        $payment = FlyerMarkPayment::create([
            'event_page_id' => $event->id,
            'user_id' => $user->id,
            'title' => Str::limit((string) $event->title, 150, ''),
            'amount' => self::price() * 100,
            'reference' => 'FM-'.Str::upper(Str::random(12)),
            'status' => FlyerMarkPayment::PENDING,
        ]);

        // Only used if the pay window can't open on the page itself.
        $screen = $event->kind === 'flyer' ? '/account/attending' : '/account/events';
        $callback = rtrim((string) config('rezlify.web_url'), '/').$screen;

        try {
            $started = $this->paystack->initialize($payment->reference, $payment->amount, (string) $user->email, $callback, [
                'purpose' => 'flyer_mark',
                'event' => $event->id,
            ]);
        } catch (PaymentUnavailable $e) {
            $payment->delete();

            throw $e;
        }

        return ['payment' => $payment, 'url' => $started['url'], 'access_code' => basename((string) parse_url($started['url'], PHP_URL_PATH))];
    }

    /** Picks up a payment we haven't heard about yet, so nobody is asked to pay twice. */
    public function settle(EventPage $event): void
    {
        if ($event->flyer_clean_at !== null) {
            return;
        }

        FlyerMarkPayment::query()->where('event_page_id', $event->id)->where('status', FlyerMarkPayment::PENDING)
            ->where('created_at', '>', now()->subDays(3))->latest('id')->limit(5)->get()
            ->each(fn (FlyerMarkPayment $payment) => $this->sync($payment));

        $event->refresh();
    }

    /** Safe to call any number of times. */
    public function sync(FlyerMarkPayment $payment): void
    {
        if ($payment->status !== FlyerMarkPayment::PENDING) {
            return;
        }

        $seen = $this->paystack->verify($payment->reference);
        if ($seen['status'] !== 'success' || $seen['currency'] !== 'NGN' || $seen['amount'] < $payment->amount) {
            return;
        }

        DB::transaction(function () use ($payment, $seen) {
            $locked = FlyerMarkPayment::whereKey($payment->id)->lockForUpdate()->first();
            if (! $locked || $locked->status === FlyerMarkPayment::PAID) {
                return;
            }
            $locked->forceFill(['status' => FlyerMarkPayment::PAID, 'paid_at' => now(), 'fees' => (int) ($seen['fees'] ?? 0)])->save();
            if ($locked->event_page_id !== null) {
                EventPage::query()->whereKey($locked->event_page_id)->whereNull('flyer_clean_at')->update(['flyer_clean_at' => now()]);
            }
        });
    }
}
