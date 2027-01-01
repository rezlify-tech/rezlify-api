<?php

namespace App\Services\Payments;

use App\Models\AiTopUp;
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

    /** Safe to call any number of times. */
    public function sync(AiTopUp $topUp): AiTopUp
    {
        if ($topUp->status !== AiTopUp::PENDING) {
            return $topUp;
        }

        $seen = $this->paystack->verify($topUp->reference);
        if ($seen['status'] === 'success' && $seen['currency'] === 'NGN' && $seen['amount'] >= $topUp->amount) {
            DB::transaction(function () use ($topUp, $seen) {
                $locked = AiTopUp::whereKey($topUp->id)->lockForUpdate()->first();
                if ($locked && $locked->status !== AiTopUp::PAID) {
                    $locked->forceFill(['status' => AiTopUp::PAID, 'paid_at' => now(), 'expires_at' => now()->addHours(24), 'fees' => (int) ($seen['fees'] ?? 0)])->save();
                }
            });
        }

        return $topUp->fresh();
    }
}
