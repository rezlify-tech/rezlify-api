<?php

namespace App\Services\Payments;

use App\Models\AiTopUp;
use App\Models\RezaiPlan;
use App\Models\User;
use App\Support\AiAllowance;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Payment for extra AI tries, through Paystack. As with other purchases, a notice is never trusted on its own:
 * we ask Paystack before giving the tries, and give them once however many times we are told.
 */
class AiTopUpPayments
{
    public function __construct(private Paystack $paystack) {}

    /**
     * @return array{topUp: AiTopUp, url: string, access_code: string}
     *
     * @throws PaymentUnavailable
     */
    public function start(User $user, string $feature): array
    {
        $topUp = AiTopUp::create([
            'user_id' => $user->id,
            'feature' => $feature,
            'uses' => AiAllowance::pack($feature),
            'amount' => AiAllowance::price($feature) * 100,
            'reference' => 'AI-'.Str::upper(Str::random(12)),
            'status' => AiTopUp::PENDING,
        ]);

        // Only used if the pay window can't open on the page itself.
        $home = $feature === 'rezai' ? config('rezai.url') : config('rezlify.web_url');
        $callback = rtrim((string) $home, '/').'/?aitopup='.$topUp->reference;

        try {
            $started = $this->paystack->initialize($topUp->reference, $topUp->amount, (string) $user->email, $callback, [
                'purpose' => 'ai_top_up',
                'feature' => $feature,
            ]);
        } catch (PaymentUnavailable $e) {
            $topUp->delete();

            throw $e;
        }

        return ['topUp' => $topUp, 'url' => $started['url'], 'access_code' => basename((string) parse_url($started['url'], PHP_URL_PATH))];
    }

    /**
     * Rezlify AI credits: a pack, or a month of the plan.
     *
     * @return array{topUp: AiTopUp, url: string, access_code: string}
     *
     * @throws PaymentUnavailable
     */
    public function startCredits(User $user, string $kind, int $price, int $credits): array
    {
        $topUp = $this->record($user, $kind, $price * 100, $credits);
        $callback = rtrim((string) config('rezai.url'), '/').'/?aitopup='.$topUp->reference;

        try {
            $started = $this->paystack->initialize($topUp->reference, $topUp->amount, (string) $user->email, $callback, ['purpose' => 'ai_top_up', 'feature' => 'rezai']);
        } catch (PaymentUnavailable $e) {
            $topUp->delete();

            throw $e;
        }

        return ['topUp' => $topUp, 'url' => $started['url'], 'access_code' => basename((string) parse_url($started['url'], PHP_URL_PATH))];
    }

    /** A payment we are waiting for. $kind is pack, plan (first month) or renewal. */
    public function record(User $user, string $kind, int $kobo, int $credits): AiTopUp
    {
        return AiTopUp::create([
            'user_id' => $user->id,
            'feature' => 'rezai',
            'kind' => $kind,
            'uses' => $credits,
            'amount' => $kobo,
            'reference' => 'AI-'.Str::upper(Str::random(12)),
            'status' => AiTopUp::PENDING,
        ]);
    }

    /** Safe to call any number of times. */
    public function sync(AiTopUp $topUp): AiTopUp
    {
        if ($topUp->status === AiTopUp::PAID) {
            return $topUp;
        }

        $seen = $this->paystack->verify($topUp->reference);
        if ($seen['status'] === 'success' && $seen['currency'] === 'NGN' && $seen['amount'] >= $topUp->amount) {
            DB::transaction(function () use ($topUp, $seen) {
                $locked = AiTopUp::whereKey($topUp->id)->lockForUpdate()->first();
                if ($locked && $locked->status !== AiTopUp::PAID) {
                    // Tries last a day. Bought credits last a year; the plan's are set when its month is recorded.
                    $until = $locked->feature === 'rezai' ? now()->addMonths(12) : now()->addHours(24);
                    $locked->forceFill(['status' => AiTopUp::PAID, 'paid_at' => now(), 'expires_at' => $until, 'fees' => (int) ($seen['fees'] ?? 0)])->save();
                    if (in_array($locked->kind, ['plan', 'renewal'], true)) {
                        RezaiPlan::paid($locked, (array) ($seen['authorization'] ?? []));
                    }
                }
            });
        }

        return $topUp->fresh();
    }
}
