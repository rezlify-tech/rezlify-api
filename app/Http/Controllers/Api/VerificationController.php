<?php

namespace App\Http\Controllers\Api;

use App\Enums\VerificationStatus;
use App\Http\Controllers\Controller;
use App\Models\IdentityVerification;
use App\Models\PayoutAccount;
use App\Models\User;
use App\Services\Identity\IdentityProvider;
use App\Services\Identity\ProviderUnavailable;
use App\Support\AppSettings;
use App\Support\Emails;
use App\Support\NameMatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Getting paid (for anyone who takes money through Rezlify: Buy now sellers and artisans):
 *   1. Identity: BVN + a selfie taken on the spot. Automatic checks first: a live person (not a
 *      photo of a photo or a screen), the face matches the BVN photo, the name is readable.
 *      If they pass, it waits for our team to look at the selfie (pending).
 *   2. Payout account: a bank account in the same name (can be added while our team checks).
 * Our team approves → the Verified badge, Buy now on their ads, and invoices for jobs. A business
 * gets the selfie as its business page's profile picture (they're told before taking it).
 */
class VerificationController extends Controller
{
    public function __construct(private IdentityProvider $provider) {}

    /** GET /api/verification: where the signed-in user is in the process. */
    public function status(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->present($request->user())]);
    }

    /** GET /api/verification/banks: for the bank dropdown (cached for a day). */
    public function banks(): JsonResponse
    {
        try {
            $banks = Cache::remember('verification:banks', now()->addDay(), fn () => $this->provider->banks());
        } catch (ProviderUnavailable $e) {
            report($e);
            abort(503, "We can't load the list of banks right now. Please try again shortly.");
        }

        return response()->json(['data' => $banks]);
    }

    /** POST /api/verification/identity  multipart { number (BVN), selfie (image), consent } */
    public function identity(Request $request): JsonResponse
    {
        $this->ensureOpen();
        $me = $request->user();

        $data = $request->validate([
            // BVN only: it ties the person to the bank account they're paid into.
            'type' => ['nullable', 'in:bvn'],
            'number' => ['required', 'string', 'regex:/^\d{11}$/'],
            'selfie' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'consent' => ['accepted'],
        ], [
            'number.required' => 'Enter your BVN.',
            'number.regex' => 'Enter your 11-digit BVN.',
            'type.in' => 'Use your BVN.',
            'selfie.required' => 'Take a selfie so we can match your face.',
            'selfie.max' => 'The selfie must be 5MB or smaller.',
            'consent.accepted' => 'Please agree to the check to continue.',
        ]);

        $data['type'] = 'bvn';
        if ($me->identityVerification()->exists()) {
            abort(409, 'Your identity is already verified.');
        }
        if ($me->pendingIdentityVerification()->exists()) {
            abort(409, 'Our team is already checking your details. We\'ll email you soon.');
        }

        $hash = IdentityVerification::fingerprint($data['type'], $data['number']);
        $usedElsewhere = IdentityVerification::query()
            ->where('id_hash', $hash)
            ->whereIn('status', [VerificationStatus::Approved, VerificationStatus::Pending])
            ->where('user_id', '!=', $me->id)
            ->exists();
        if ($usedElsewhere) {
            abort(422, 'This '.strtoupper($data['type']).' is already linked to another Rezlify account. Contact support if this is a mistake.');
        }

        // Sent to the provider for the checks. Kept privately only if they pass, for our team to see.
        $selfie = base64_encode((string) file_get_contents($request->file('selfie')->getRealPath()));
        $label = strtoupper($data['type']);

        try {
            // 1. Is it a live person? (stops printed photos and pictures on a screen)
            $live = $this->provider->liveness($selfie);

            $livenessReason = match (true) {
                ! $live->faceDetected => "We couldn't see your face clearly. Take the selfie again, facing the camera in good light.",
                ! $live->passed || $live->score < (float) config('rezlify.verification.min_liveness_score', 70) => "We couldn't confirm a live selfie. Take it again yourself, facing the camera in good light. Photos of photos or screens aren't accepted.",
                default => null,
            };

            if ($livenessReason) {
                IdentityVerification::create([
                    'user_id' => $me->id,
                    'type' => $data['type'],
                    'provider' => (string) config('rezlify.verification.provider'),
                    'id_last4' => substr($data['number'], -4),
                    'id_hash' => $hash,
                    'liveness_score' => $live->score,
                    'status' => VerificationStatus::Rejected,
                    'rejection_reason' => $livenessReason,
                ]);
                abort(422, $livenessReason);
            }

            // 2. Does the face match the photo on the BVN/NIN record?
            $result = $this->provider->verifyWithSelfie($data['type'], $data['number'], $selfie);
        } catch (ProviderUnavailable $e) {
            report($e);
            abort(503, "We couldn't reach the verification service. Please try again in a few minutes.");
        }

        $minScore = (float) config('rezlify.verification.min_selfie_score', 70);
        $reason = match (true) {
            ! $result->found => "We couldn't find that {$label}. Check the number and try again.",
            ! $result->selfieMatched || $result->selfieScore < $minScore => "Your selfie didn't match the photo on your {$label}. Try again in good light, facing the camera, without glasses or a cap.",
            ! $result->firstName || ! $result->lastName => "We couldn't read the name on your {$label}. Please contact support.",
            default => null,
        };

        $check = IdentityVerification::create([
            'user_id' => $me->id,
            'type' => $data['type'],
            'provider' => (string) config('rezlify.verification.provider'),
            'provider_reference' => $result->reference,
            'id_last4' => substr($data['number'], -4),
            'id_hash' => $hash,
            'name_on_record' => $result->found ? $result->fullName() : null,
            'first_name' => $result->firstName,
            'middle_name' => $result->middleName,
            'last_name' => $result->lastName,
            'selfie_score' => $result->selfieScore,
            'liveness_score' => $live->score,
            // Passed the automatic checks: now our team looks at the selfie.
            'status' => $reason ? VerificationStatus::Rejected : VerificationStatus::Pending,
            'rejection_reason' => $reason,
        ]);

        if ($reason) {
            abort(422, $reason);
        }

        // Private disk: only staff can see it, through the admin review.
        $path = $request->file('selfie')->storeAs("selfies/{$me->id}", $check->id.'-'.Str::random(10).'.jpg', 'local');
        $check->forceFill(['selfie_path' => $path])->save();
        Emails::verificationSubmitted($check->load('user'));

        return response()->json([
            'message' => "Thanks, {$check->first_name}. Our team will confirm your details, usually within a working day. Add your bank account meanwhile.",
            'data' => $this->present($me->fresh()),
        ]);
    }

    /**
     * POST /api/verification/account/lookup  { bank_code, account_number }
     * Shows the account name before saving, and whether it matches.
     */
    public function lookup(Request $request): JsonResponse
    {
        $this->ensureOpen();
        $me = $request->user();
        $data = $this->validateAccount($request);
        $name = $this->resolveName($data['bank_code'], $data['account_number']);
        $identity = $this->currentIdentity($me);

        return response()->json([
            'accountName' => $name,
            'matches' => $identity ? NameMatcher::matches($name, $identity->first_name, $identity->last_name) : null,
        ]);
    }

    /** POST /api/verification/account  { bank_code, account_number }: save the payout account. */
    public function account(Request $request): JsonResponse
    {
        $this->ensureOpen();
        $me = $request->user();
        $data = $this->validateAccount($request);

        $identity = $this->currentIdentity($me);
        if (! $identity) {
            abort(422, 'Confirm your identity (BVN and selfie) first, then add your bank account.');
        }

        $name = $this->resolveName($data['bank_code'], $data['account_number']);
        if (! NameMatcher::matches($name, $identity->first_name, $identity->last_name)) {
            abort(422, "This account is in the name \"{$name}\". Your payout account must be in your own name ({$identity->first_name} {$identity->last_name}).");
        }

        $bankName = collect($this->bankList())->firstWhere('code', $data['bank_code'])['name'] ?? $data['bank_code'];

        DB::transaction(function () use ($me, $data, $name, $bankName) {
            $me->payoutAccounts()->update(['is_default' => false]);

            $account = new PayoutAccount([
                'bank_code' => $data['bank_code'],
                'bank_name' => $bankName,
                'account_number' => $data['account_number'],
                'account_name' => $name,
                'is_default' => true,
            ]);
            $account->user_id = $me->id;
            $account->forceFill(['verified_at' => now()])->save();
        });

        $me->refreshVerified();

        return response()->json([
            'message' => 'Bank account added.',
            'data' => $this->present($me->fresh()),
        ]);
    }

    /* -------------------------------- helpers -------------------------------- */

    /** @return array{bank_code: string, account_number: string} */
    /** An admin can pause verification from Admin → Settings. */
    private function ensureOpen(): void
    {
        if (! AppSettings::verificationOpen()) {
            abort(503, 'Seller verification is coming soon. Our developers are working on it.');
        }
    }

    private function validateAccount(Request $request): array
    {
        $data = $request->validate([
            'bank_code' => ['required', 'string', 'max:10'],
            'account_number' => ['required', 'string', 'regex:/^\d{10}$/'],
        ], ['account_number.regex' => 'Enter the 10-digit account number.']);

        if (! collect($this->bankList())->contains('code', $data['bank_code'])) {
            abort(422, 'Pick your bank from the list.');
        }

        return $data;
    }

    private function bankList(): array
    {
        try {
            return Cache::remember('verification:banks', now()->addDay(), fn () => $this->provider->banks());
        } catch (ProviderUnavailable $e) {
            report($e);
            abort(503, "We can't check bank accounts right now. Please try again shortly.");
        }
    }

    private function resolveName(string $bankCode, string $accountNumber): string
    {
        try {
            $name = $this->provider->accountName($bankCode, $accountNumber);
        } catch (ProviderUnavailable $e) {
            report($e);
            abort(503, "We can't check bank accounts right now. Please try again shortly.");
        }

        if (! $name) {
            abort(422, "We couldn't find that account. Check the number and the bank.");
        }

        return $name;
    }

    /** Approved, or passed the automatic checks and waiting for our team: its name is what the bank account must match. */
    private function currentIdentity(User $me): ?IdentityVerification
    {
        return $me->identityVerification()->first() ?? $me->pendingIdentityVerification()->first();
    }

    private function present(User $me): array
    {
        $identity = $me->identityVerification()->first();
        $lastAttempt = $me->identityVerifications()->latest('id')->first();
        $account = $me->payoutAccounts()->where('is_default', true)->whereNotNull('verified_at')->first();
        $verifiedAt = User::query()->whereKey($me->id)->value('verified_at');

        return [
            'isOpen' => AppSettings::verificationOpen(),
            'isVerified' => $verifiedAt !== null,
            'identity' => $identity ? [
                'status' => 'approved',
                'type' => $identity->type,
                'last4' => $identity->id_last4,
                'name' => trim($identity->first_name.' '.$identity->last_name),
                'verifiedAt' => $identity->verified_at?->toIso8601String(),
            ] : ($lastAttempt ? [
                'status' => $lastAttempt->status->value,
                'type' => $lastAttempt->type,
                'last4' => $lastAttempt->id_last4,
                'name' => $lastAttempt->status === VerificationStatus::Pending ? trim($lastAttempt->first_name.' '.$lastAttempt->last_name) : null,
                'submittedAt' => $lastAttempt->created_at?->toIso8601String(),
                'reason' => $lastAttempt->rejection_reason,
            ] : null),
            // Approved, the selfie becomes their business page's profile picture.
            'hasBusiness' => $me->shop()->where('status', 'active')->exists(),
            'payoutAccount' => $account ? [
                'bankName' => $account->bank_name,
                'last4' => $account->account_last4,
                'accountName' => $account->account_name,
            ] : null,
        ];
    }
}
