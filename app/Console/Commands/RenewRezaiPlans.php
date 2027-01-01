<?php

namespace App\Console\Commands;

use App\Models\AiTopUp;
use App\Models\RezaiPlan;
use App\Services\Payments\AiTopUpPayments;
use App\Services\Payments\PaymentUnavailable;
use App\Services\Payments\Paystack;
use App\Support\Emails;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class RenewRezaiPlans extends Command
{
    protected $signature = 'rezai:renew';

    protected $description = 'Charge due Rezlify AI monthly plans, and remind people who pay by hand';

    /** Days we try a card that fails, once a day. */
    private const TRIES = 3;

    public function handle(AiTopUpPayments $payments, Paystack $paystack): int
    {
        if (! Paystack::enabled()) {
            return self::SUCCESS;
        }
        RezaiPlan::query()->where('renews', true)->where('renews_at', '<=', now())->each(function (RezaiPlan $plan) use ($payments, $paystack) {
            try {
                Cache::lock('rezai:renew:'.$plan->id, 120)->get(fn () => $this->renew($plan->fresh(), $payments, $paystack));
            } catch (Throwable $e) {
                report($e);
            }
        });

        // Paid by transfer or USSD: it does not renew itself, so say so in good time.
        RezaiPlan::query()->where('renews', false)->whereNull('cancelled_at')->whereNull('reminded_at')
            ->whereBetween('renews_at', [now(), now()->addDays(3)])->each(function (RezaiPlan $plan) {
                if ($plan->user?->isActive()) {
                    Emails::rezaiPlan($plan->user, 'Your Rezlify AI plan ends soon', 'Your monthly plan ends on '.$plan->renews_at->timezone('Africa/Lagos')->format('j F').'. It does not renew by itself. Pay again to keep getting credits every month.');
                }
                $plan->forceFill(['reminded_at' => now()])->save();
            });

        return self::SUCCESS;
    }

    private function renew(?RezaiPlan $plan, AiTopUpPayments $payments, Paystack $paystack): void
    {
        if (! $plan || ! $plan->renews || $plan->renews_at->isFuture()) {
            return;
        }
        $user = $plan->user;
        if (! $user || $user->trashed() || ! $user->isActive() || ! $plan->authorization) {
            $plan->forceFill(['renews' => false, 'authorization' => null])->save();

            return;
        }

        // A charge we have not heard the end of is asked about first, never made twice.
        $waiting = AiTopUp::query()->where('user_id', $plan->user_id)->where('kind', 'renewal')->where('status', AiTopUp::PENDING)->latest('id')->first();
        if ($waiting) {
            $this->settle($plan, $waiting, $payments, $paystack);

            return;
        }
        if ($plan->tried_at?->gt(now()->subHours(23))) {
            return;
        }

        $topUp = $payments->record($user, 'renewal', $plan->amount, $plan->credits);
        $plan->forceFill(['tried_at' => now(), 'attempts' => $plan->attempts + 1])->save();
        try {
            $paystack->chargeAuthorization($topUp->reference, $topUp->amount, (string) $user->email, $plan->authorization);
        } catch (PaymentUnavailable $e) {
            report($e);
        }
        $this->settle($plan->fresh(), $topUp, $payments, $paystack);
    }

    private function settle(RezaiPlan $plan, AiTopUp $topUp, AiTopUpPayments $payments, Paystack $paystack): void
    {
        if ($payments->sync($topUp)->status === AiTopUp::PAID) {
            return;
        }
        $status = $paystack->verify($topUp->reference)['status'];
        // Only a clear no counts. Anything unclear is asked about again, never charged twice.
        if (! in_array($status, ['failed', 'not_found', 'abandoned', 'reversed'], true)) {
            return;
        }
        $topUp->forceFill(['status' => 'failed'])->save();

        if ($plan->attempts >= self::TRIES) {
            $plan->forceFill(['renews' => false, 'authorization' => null, 'cancelled_at' => now()])->save();
            Emails::rezaiPlan($plan->user, 'Your Rezlify AI plan has ended', 'We could not charge your card, so your monthly plan has ended. You can start it again whenever you like.');
        } elseif ($plan->attempts === 1) {
            Emails::rezaiPlan($plan->user, 'We could not renew your Rezlify AI plan', 'Your card was not charged. We will try again tomorrow. Please check that it has enough money on it.');
        }
    }
}
