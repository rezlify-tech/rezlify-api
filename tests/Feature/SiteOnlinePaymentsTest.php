<?php

use App\Models\PayoutAccount;
use App\Models\Site;
use App\Models\User;
use App\Services\Payments\Paystack;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function opSite(string $name, bool $account): Site
{
    $owner = User::factory()->create();
    Sanctum::actingAs($owner);
    test()->postJson('/api/me/site', ['template_key' => 'anchor', 'title' => 'Zuri', 'name' => $name])->assertCreated();
    if ($account) {
        PayoutAccount::create(['user_id' => $owner->id, 'bank_code' => '058', 'bank_name' => 'GTBank', 'account_number' => '0123456789', 'account_name' => 'ZURI', 'is_default' => true])->forceFill(['verified_at' => now()])->save();
    }

    return Site::firstWhere('name', $name);
}

beforeEach(function () {
    config(['services.paystack.secret_key' => 'sk_test_x']);
});

it('does not offer online payment until the owner has a verified bank account', function () {
    $site = opSite('zurinoacct', false);

    expect(Paystack::siteCanTakePayments($site))->toBeFalse();
    $this->getJson('/api/me/site/card-fee')->assertOk()->assertJsonPath('data.has_account', false)->assertJsonPath('data.live', false);
});

it('offers online payment once there is a verified account', function () {
    $site = opSite('zuriacct', true);

    expect(Paystack::siteCanTakePayments($site->fresh()))->toBeTrue();
    $this->getJson('/api/me/site/card-fee')->assertJsonPath('data.has_account', true)->assertJsonPath('data.online', true)->assertJsonPath('data.live', true);
});

it('lets the owner switch online payment off and on', function () {
    $site = opSite('zurioff', true);

    $this->putJson('/api/me/site/card-fee', ['online' => false])->assertOk()->assertJsonPath('data.online', false)->assertJsonPath('data.live', false);
    expect(Paystack::siteCanTakePayments($site->fresh()))->toBeFalse();

    $this->putJson('/api/me/site/card-fee', ['online' => true])->assertJsonPath('data.live', true);
});

it('keeps the card fee choice when only the switch changes', function () {
    opSite('zurikeep', true);

    $this->putJson('/api/me/site/card-fee', ['payer' => 'customer'])->assertOk();
    $this->putJson('/api/me/site/card-fee', ['online' => false])->assertJsonPath('data.payer', 'customer');
});

it('is off for everyone when the key is missing', function () {
    config(['services.paystack.secret_key' => '']);
    $site = opSite('zurinokey', true);

    expect(Paystack::siteCanTakePayments($site->fresh()))->toBeFalse();
});
