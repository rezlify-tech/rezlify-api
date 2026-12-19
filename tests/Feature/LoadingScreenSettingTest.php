<?php

use App\Models\Setting;
use App\Support\AppSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('keeps the loading screen hidden until an admin turns it on', function () {
    expect(AppSettings::get('loading_screen'))->toBe('off');
    $this->getJson('/api/features')->assertOk()->assertJsonPath('loadingScreen', false);

    Setting::set('loading_screen', 'on');
    expect(AppSettings::loadingScreenOn())->toBeTrue();
    $this->getJson('/api/features')->assertOk()->assertJsonPath('loadingScreen', true);

    Setting::set('loading_screen', 'off');
    $this->getJson('/api/features')->assertOk()->assertJsonPath('loadingScreen', false);
});

it('accepts only on or off for the loading screen setting', function () {
    $rules = AppSettings::rules();
    expect($rules)->toHaveKey('loading_screen');
    expect(implode(',', $rules['loading_screen']))->toContain('in:off,on');
});
