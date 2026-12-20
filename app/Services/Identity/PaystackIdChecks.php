<?php

namespace App\Services\Identity;

use App\Enums\VerificationStatus;
use App\Models\IdentityVerification;
use App\Models\PaystackIdCheck;
use App\Models\PayoutAccount;
use App\Support\Emails;
use App\Support\NameMatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/** Finishes a Paystack BVN and bank account check, whichever way we hear of it (webhook, or asking Paystack). */
class PaystackIdChecks
{
    public function __construct(private PaystackProvider $paystack) {}

    /** A webhook says Paystack finished a check. Never trust the notice's content beyond who it is about. */
    public function settle(string $event, array $data): void
    {
        $code = (string) ($data['customer_code'] ?? '');
        $check = $code !== '' ? PaystackIdCheck::query()->where('customer_code', $code)->where('state', PaystackIdCheck::CHECKING)->latest('id')->first() : null;
        if (! $check) {
            return;
        }

        if ($event === 'customeridentification.failed') {
            $this->fail($check, $this->friendly((string) ($data['reason'] ?? '')));

            return;
        }

        $this->markPassed($check);
    }

    /** The webhook may never have come: ask Paystack whether the customer is now validated. */
    public function refresh(PaystackIdCheck $check): void
    {
        if ($check->state !== PaystackIdCheck::CHECKING) {
            return;
        }

        try {
            $names = $this->paystack->customerNames($check->customer_code);
        } catch (ProviderUnavailable $e) {
            report($e);

            return;
        }

        if ($names && $names['identified']) {
            $this->markPassed($check);
        }
    }

    /** Paystack has validated this person: save the identity (for our team's look at the selfie) and the verified bank account. */
    public function markPassed(PaystackIdCheck $check): void
    {
        try {
            $names = $this->paystack->customerNames($check->customer_code);
        } catch (ProviderUnavailable $e) {
            report($e);

            return; // still checking: it is asked again when the person looks, so nothing is lost
        }

        // Paystack renames the customer to the name on the BVN once it is validated.
        $first = $names['first'] ?? $check->first_name;
        $last = $names['last'] ?? $check->last_name;

        if (! NameMatcher::matches((string) $check->account_name, $first, $last)) {
            $this->fail($check, "The bank account is in the name \"{$check->account_name}\", which is not the name on your BVN. Use an account in your own name.");

            return;
        }

        $identity = DB::transaction(function () use ($check, $first, $last) {
            $identity = IdentityVerification::create([
                'user_id' => $check->user_id,
                'type' => 'bvn',
                'provider' => 'paystack',
                'provider_reference' => $check->customer_code,
                'id_last4' => $check->id_last4,
                'id_hash' => $check->id_hash,
                'name_on_record' => trim($first.' '.$last),
                'first_name' => $first,
                'last_name' => $last,
                'liveness_score' => 0,
                'status' => VerificationStatus::Pending,
            ]);
            $identity->forceFill(['selfie_path' => $check->selfie_path])->save();

            PayoutAccount::query()->where('user_id', $check->user_id)->update(['is_default' => false]);
            $account = new PayoutAccount([
                'bank_code' => $check->bank_code,
                'bank_name' => $check->bank_name,
                'account_number' => $check->account_number,
                'account_name' => $check->account_name,
                'is_default' => true,
            ]);
            $account->user_id = $check->user_id;
            $account->forceFill(['verified_at' => now()])->save();

            $check->forceFill(['state' => PaystackIdCheck::PASSED, 'settled_at' => now(), 'failure_reason' => null])->save();

            return $identity;
        });

        try {
            Emails::verificationSubmitted($identity->load('user'));
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function fail(PaystackIdCheck $check, string $reason): void
    {
        if ($check->selfie_path) {
            Storage::disk('local')->delete($check->selfie_path);
        }
        $check->forceFill(['state' => PaystackIdCheck::FAILED, 'failure_reason' => $reason, 'settled_at' => now(), 'selfie_path' => null])->save();
    }

    private function friendly(string $reason): string
    {
        $reason = strtolower($reason);

        return match (true) {
            str_contains($reason, 'name or bvn') => "The name you typed doesn't match the name on your BVN. Type your name exactly as it is on your BVN.",
            str_contains($reason, 'number or bvn') => "That BVN isn't linked to this bank account. Use the bank account you opened with that BVN.",
            str_contains($reason, 'resolved') => "We couldn't confirm your account with the bank. Check the details and try again.",
            default => "We couldn't confirm your BVN and bank account. Check them and try again.",
        };
    }
}
