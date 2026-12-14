<?php

use App\Models\Setting;
use App\Support\AppSettings;
use App\Support\PublishingAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;

uses(RefreshDatabase::class);

it('starts at 9,800 naira until an admin changes it', function () {
    expect(PublishingAccess::priceNaira())->toBe(9800)
        ->and(PublishingAccess::priceKobo())->toBe(980000);
});

it('uses the price an admin sets, in naira and in kobo', function () {
    Setting::set('website_publish_price_naira', 12500);

    expect(PublishingAccess::priceNaira())->toBe(12500)
        ->and(PublishingAccess::priceKobo())->toBe(1250000);
});

it('only accepts a sensible price in the admin form', function () {
    $check = fn ($v) => Validator::make(['website_publish_price_naira' => $v], AppSettings::rules())->passes();

    expect($check(15000))->toBeTrue()
        ->and($check(99))->toBeFalse()
        ->and($check(1000001))->toBeFalse()
        ->and($check('abc'))->toBeFalse();
});
