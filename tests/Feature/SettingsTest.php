<?php

use App\Models\Order;
use App\Models\SettingChange;
use App\Models\User;
use App\Support\AppSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('shows admins the settings with their current values', function () {
    Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

    $res = $this->getJson('/api/admin/settings')->assertOk();
    $byKey = collect($res->json('data'))->keyBy('key');

    expect($byKey['fee_percent']['value'])->toEqual(1.5)
        ->and($byKey['fee_cap_naira']['value'])->toBe(3000)
        ->and($byKey['listings_approval']['options'])->toHaveCount(3);
});

it('hides settings from moderators and normal users', function () {
    Sanctum::actingAs(User::factory()->create(['role' => 'moderator']));
    $this->getJson('/api/admin/settings')->assertNotFound();
    $this->patchJson('/api/admin/settings', ['fee_percent' => 5])->assertNotFound();

    Sanctum::actingAs(User::factory()->create());
    $this->getJson('/api/admin/settings')->assertNotFound();
});

it('lets an admin change the fee, which new orders use, and keeps a record', function () {
    $admin = User::factory()->create(['role' => 'admin', 'name' => 'Ada Admin']);
    Sanctum::actingAs($admin);

    $this->patchJson('/api/admin/settings', ['fee_percent' => 2, 'fee_cap_naira' => 5000])
        ->assertOk()
        ->assertJsonPath('changes.0.by', 'Ada Admin');

    // ₦100,000 at 2% = ₦2,000; ₦1,000,000 at 2% = ₦20,000, capped at ₦5,000.
    expect(Order::amountsFor(10_000_000)['fee_amount'])->toBe(200_000)
        ->and(Order::amountsFor(100_000_000)['fee_amount'])->toBe(500_000)
        ->and(SettingChange::where('key', 'fee_percent')->first())
        ->old_value->toBe('1.5')
        ->new_value->toBe('2');

    // Saving the same value again records nothing new.
    $this->patchJson('/api/admin/settings', ['fee_percent' => 2])->assertOk();
    expect(SettingChange::count())->toBe(2);
});

it('refuses values outside the safe range', function () {
    Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

    $this->patchJson('/api/admin/settings', [
        'fee_percent' => 50,
        'auto_release_hours' => 2,
        'listings_approval' => 'whatever',
    ])->assertJsonValidationErrors(['fee_percent', 'auto_release_hours', 'listings_approval']);

    expect(AppSettings::get('fee_percent'))->toEqual(1.5);
});

it('uses the admin\'s choice for how new ads go live', function () {
    Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
    $this->patchJson('/api/admin/settings', ['listings_approval' => 'manual'])->assertOk();

    expect(AppSettings::get('listings_approval'))->toBe('manual');
});
