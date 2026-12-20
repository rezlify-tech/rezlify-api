<?php

namespace App\Http\Controllers\Api;

use App\Enums\VerificationStatus;
use App\Http\Controllers\Controller;
use App\Models\IdentityVerification;
use App\Models\PaystackIdCheck;
use App\Services\Identity\PaystackIdChecks;
use App\Services\Identity\PaystackProvider;
use App\Services\Identity\ProviderUnavailable;
use App\Support\AppSettings;
use App\Support\NameMatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Seller verification when IDENTITY_PROVIDER=paystack: the BVN, bank account and selfie go in one step.
 * Paystack checks the BVN against the bank account and answers by webhook; our team then looks at the selfie.
 */
class PaystackIdentityController extends Controller
{
    public function __construct(private PaystackProvider $paystack) {}

    /** POST /api/verification/check  multipart { number (BVN), first_name, last_name, bank_code, account_number, selfie, consent } */
    public function store(Request $request): JsonResponse
    {
        $this->ensureReady();
        $me = $request->user();

        $data = $request->validate([
            'number' => ['required', 'string', 'regex:/^\d{11}$/'],
            'first_name' => ['required', 'string', 'max:60'],
            'last_name' => ['required', 'string', 'max:60'],
            'bank_code' => ['required', 'string', 'max:10'],
            'account_number' => ['required', 'string', 'regex:/^\d{10}$/'],
            'selfie' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'consent' => ['accepted'],
        ], [
            'number.required' => 'Enter your BVN.',
            'number.regex' => 'Enter your 11-digit BVN.',
            'first_name.required' => 'Enter your first name as it is on your BVN.',
            'last_name.required' => 'Enter your last name as it is on your BVN.',
            'account_number.regex' => 'Enter the 10-digit account number.',
            'selfie.required' => 'Take a selfie so our team can see it is you.',
            'selfie.max' => 'The selfie must be 5MB or smaller.',
            'consent.accepted' => 'Please agree to the check to continue.',
        ]);

        if ($me->identityVerification()->exists()) {
            abort(409, 'Your identity is already verified.');
        }
        if ($me->pendingIdentityVerification()->exists()) {
            abort(409, 'Our team is already checking your details. We\'ll email you soon.');
        }
        if (PaystackIdCheck::query()->where('user_id', $me->id)->where('state', PaystackIdCheck::CHECKING)->exists()) {
            abort(409, 'We are still checking your details with your bank. This usually takes a few minutes.');
        }

        $hash = IdentityVerification::fingerprint('bvn', $data['number']);
        $usedElsewhere = IdentityVerification::query()
            ->where('id_hash', $hash)
            ->whereIn('status', [VerificationStatus::Approved, VerificationStatus::Pending])
            ->where('user_id', '!=', $me->id)
            ->exists();
        if ($usedElsewhere) {
            abort(422, 'This BVN is already linked to another Rezlify account. Contact support if this is a mistake.');
        }

        try {
            $banks = Cache::remember('verification:banks', now()->addDay(), fn () => $this->paystack->banks());
            $bank = collect($banks)->firstWhere('code', $data['bank_code']);
            if (! $bank) {
                abort(422, 'Pick your bank from the list.');
            }

            $name = $this->paystack->accountName($data['bank_code'], $data['account_number']);
            if (! $name) {
                abort(422, "We couldn't find that account. Check the number and the bank.");
            }
            if (! NameMatcher::matches($name, $data['first_name'], $data['last_name'])) {
                abort(422, "This account is in the name \"{$name}\". It must be in your own name, the same as on your BVN.");
            }

            $started = $this->paystack->startValidation($me, $data['first_name'], $data['last_name'], $data['number'], $data['bank_code'], $data['account_number']);
        } catch (ProviderUnavailable $e) {
            report($e);
            abort(503, "We couldn't reach the verification service. Please try again in a few minutes.");
        }

        if ($started['error']) {
            abort(422, $started['error']);
        }

        // Private disk: only staff can see it, through the admin review, once the bank check has passed.
        $path = $request->file('selfie')->storeAs("selfies/{$me->id}", 'pending-'.Str::random(16).'.jpg', 'local');

        $check = PaystackIdCheck::create([
            'user_id' => $me->id,
            'customer_code' => $started['code'],
            'id_last4' => substr($data['number'], -4),
            'id_hash' => $hash,
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'],
            'bank_code' => $data['bank_code'],
            'bank_name' => $bank['name'],
            'account_number' => $data['account_number'],
            'account_name' => $name,
            'selfie_path' => $path,
        ]);

        // Validated before with the same details (for example after our team turned the first try down): Paystack sends no new answer.
        if ($started['already']) {
            app(PaystackIdChecks::class)->markPassed($check);
            $check = $check->fresh();
        }

        return response()->json(['message' => 'Checking with your bank. This usually takes a few minutes.', 'data' => $this->present($check)], 202);
    }

    /** GET /api/verification/check: where the latest check stands. */
    public function show(Request $request): JsonResponse
    {
        $this->ensureReady();
        $check = PaystackIdCheck::query()->where('user_id', $request->user()->id)->latest('id')->first();

        // The webhook can be late or lost: ask Paystack now and then.
        if ($check && $check->state === PaystackIdCheck::CHECKING && $check->created_at->lt(now()->subSeconds(90)) && Cache::add("idcheck-refresh:{$check->id}", 1, 30)) {
            app(PaystackIdChecks::class)->refresh($check);
            $check = $check->fresh();
        }

        return response()->json(['data' => $this->present($check)]);
    }

    private function present(?PaystackIdCheck $check): array
    {
        return [
            'state' => $check?->state ?? 'none',
            'reason' => $check?->state === PaystackIdCheck::FAILED ? $check->failure_reason : null,
            'bankName' => $check?->bank_name,
            'accountLast4' => $check ? substr((string) $check->account_number, -4) : null,
        ];
    }

    private function ensureReady(): void
    {
        if (config('rezlify.verification.provider') !== 'paystack') {
            abort(404);
        }
        if (! AppSettings::verificationOpen()) {
            abort(503, 'Seller verification is coming soon. Our developers are working on it.');
        }
    }
}
