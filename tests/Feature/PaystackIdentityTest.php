<?php

use App\Enums\VerificationStatus;
use App\Models\IdentityVerification;
use App\Models\PaystackIdCheck;
use App\Models\PayoutAccount;
use App\Models\User;
use App\Services\Identity\PaystackIdChecks;
use App\Services\Identity\PaystackProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function pkConfig(): void
{
    config(['services.paystack.base_url' => 'https://api.paystack.co', 'services.paystack.secret_key' => 'sk_test_x']);
}

function pkCheck(?User $user = null, string $accountName = 'OKAFOR ADA'): PaystackIdCheck
{
    $user ??= User::factory()->create();

    return PaystackIdCheck::query()->create([
        'user_id' => $user->id, 'customer_code' => 'CUS_pktest1', 'id_last4' => '4906', 'id_hash' => str_repeat('a', 64),
        'first_name' => 'Ada', 'last_name' => 'Okafor', 'bank_code' => '058', 'bank_name' => 'GTBank',
        'account_number' => '0123456789', 'account_name' => $accountName, 'selfie_path' => 'selfies/x/pending-test.jpg',
    ]);
}

it('lists Nigerian banks and finds the name on an account', function () {
    pkConfig();
    Http::fake([
        'https://api.paystack.co/bank/resolve*' => Http::sequence()
            ->push(['status' => true, 'data' => ['account_name' => 'OKAFOR ADA', 'account_number' => '0123456789']])
            ->push(['status' => false, 'message' => 'Could not resolve account name'], 422),
        'https://api.paystack.co/bank*' => Http::response(['status' => true, 'data' => [
            ['name' => 'Zenith Bank', 'code' => '057', 'active' => true],
            ['name' => 'Access Bank', 'code' => '044', 'active' => true],
            ['name' => 'Old Bank', 'code' => '999', 'active' => false],
        ], 'meta' => ['next' => null]]),
    ]);

    $provider = new PaystackProvider;

    expect(array_column($provider->banks(), 'name'))->toBe(['Access Bank', 'Zenith Bank']);
    expect($provider->accountName('058', '0123456789'))->toBe('OKAFOR ADA');
    expect($provider->accountName('058', '0000000000'))->toBeNull();
});

it('starts a BVN and bank account check and keeps the customer code', function () {
    pkConfig();
    Http::fake([
        'https://api.paystack.co/customer/CUS_pkstart/identification' => Http::response(['status' => true, 'message' => 'Customer Identification in progress'], 202),
        'https://api.paystack.co/customer' => Http::response(['status' => true, 'data' => ['customer_code' => 'CUS_pkstart']]),
    ]);

    $user = User::factory()->create();
    $started = (new PaystackProvider)->startValidation($user, 'Ada', 'Okafor', '22366804906', '058', '0123456789');

    expect($started)->toBe(['code' => 'CUS_pkstart', 'error' => null, 'already' => false]);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/identification') && $r['bvn'] === '22366804906' && $r['bank_code'] === '058' && $r['type'] === 'bank_account');
});

it('turns a passed check into an identity waiting for our team and a verified bank account', function () {
    pkConfig();
    Storage::fake('local');
    Http::fake(['https://api.paystack.co/customer/CUS_pktest1' => Http::response(['status' => true, 'data' => ['first_name' => 'Ada', 'last_name' => 'Okafor', 'identified' => true]])]);
    $check = pkCheck();

    app(PaystackIdChecks::class)->settle('customeridentification.success', ['customer_code' => 'CUS_pktest1']);

    expect($check->fresh()->state)->toBe(PaystackIdCheck::PASSED);
    $identity = IdentityVerification::query()->where('user_id', $check->user_id)->firstOrFail();
    expect($identity->status)->toBe(VerificationStatus::Pending)->and($identity->provider)->toBe('paystack')->and($identity->id_last4)->toBe('4906');
    $account = PayoutAccount::query()->where('user_id', $check->user_id)->firstOrFail();
    expect($account->is_default)->toBeTrue()->and($account->verified_at)->not->toBeNull()->and($account->account_name)->toBe('OKAFOR ADA');
});

it('refuses a passed check when the bank account is not in the name on the BVN', function () {
    pkConfig();
    Storage::fake('local');
    Http::fake(['https://api.paystack.co/customer/CUS_pktest1' => Http::response(['status' => true, 'data' => ['first_name' => 'Ada', 'last_name' => 'Okafor', 'identified' => true]])]);
    $check = pkCheck(null, 'SOMEBODY ELSE');

    app(PaystackIdChecks::class)->settle('customeridentification.success', ['customer_code' => 'CUS_pktest1']);

    expect($check->fresh()->state)->toBe(PaystackIdCheck::FAILED);
    expect(IdentityVerification::query()->count())->toBe(0)->and(PayoutAccount::query()->count())->toBe(0);
});

it('says why a failed check failed, and ignores notices that are not ours', function () {
    Storage::fake('local');
    $check = pkCheck();

    app(PaystackIdChecks::class)->settle('customeridentification.failed', ['customer_code' => 'CUS_unknown', 'reason' => 'Account name or BVN is incorrect']);
    expect($check->fresh()->state)->toBe(PaystackIdCheck::CHECKING);

    app(PaystackIdChecks::class)->settle('customeridentification.failed', ['customer_code' => 'CUS_pktest1', 'reason' => 'Account name or BVN is incorrect']);
    $check = $check->fresh();
    expect($check->state)->toBe(PaystackIdCheck::FAILED)->and($check->failure_reason)->toContain('name on your BVN')->and($check->selfie_path)->toBeNull();
});

it('treats a person Paystack already validated with the same details as passed', function () {
    pkConfig();
    Http::fake([
        'https://api.paystack.co/customer/CUS_pkagain/identification' => Http::response(['status' => false, 'message' => 'Customer already validated using the same credentials'], 400),
        'https://api.paystack.co/customer' => Http::response(['status' => true, 'data' => ['customer_code' => 'CUS_pkagain']]),
    ]);

    $started = (new PaystackProvider)->startValidation(User::factory()->create(), 'Ada', 'Okafor', '22366804906', '058', '0123456789');

    expect($started)->toBe(['code' => 'CUS_pkagain', 'error' => null, 'already' => true]);
});

it('finishes a check at once when Paystack already knows the person', function () {
    pkConfig();
    Storage::fake('local');
    Http::fake(['https://api.paystack.co/customer/CUS_pktest1' => Http::response(['status' => true, 'data' => ['first_name' => 'Ada', 'last_name' => 'Okafor', 'identified' => true]])]);
    $check = pkCheck();

    app(PaystackIdChecks::class)->markPassed($check);

    expect($check->fresh()->state)->toBe(PaystackIdCheck::PASSED);
    expect(IdentityVerification::query()->where('user_id', $check->user_id)->count())->toBe(1);
});
