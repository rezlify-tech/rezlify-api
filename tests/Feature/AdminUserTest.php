<?php

use App\Enums\ListingStatus;
use App\Enums\UserStatus;
use App\Models\Listing;
use App\Models\User;
use App\Notifications\RezlifyEmail;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DemoListingSeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    $this->seed([StateCitySeeder::class, CategorySeeder::class, DemoListingSeeder::class]);
    $this->seller = Listing::where('title', 'like', 'iPhone 13%')->first()->user; // Tunde, verified, has live ads
    $this->mod = User::factory()->create(['role' => 'moderator', 'name' => 'Mo Derator'])->fresh();
    $this->admin = User::factory()->create(['role' => 'admin', 'name' => 'Ada Admin'])->fresh();
});

it('finds people by name, email or phone, with filters', function () {
    $this->seller->forceFill(['phone' => '+2348031234567'])->save();
    Sanctum::actingAs($this->mod);

    $this->getJson('/api/admin/users?q='.urlencode(explode(' ', $this->seller->name)[0]))
        ->assertOk()
        ->assertJsonPath('data.0.id', $this->seller->id)
        ->assertJsonPath('data.0.isVerified', true);
    $this->getJson('/api/admin/users?q=08031234567')->assertJsonPath('data.0.id', $this->seller->id);
    $this->getJson('/api/admin/users?filter=staff')->assertJsonCount(2, 'data');
});

it('shows an account in full, without the full bank number', function () {
    Sanctum::actingAs($this->mod);

    $res = $this->getJson("/api/admin/users/{$this->seller->id}")
        ->assertOk()
        ->assertJsonPath('data.name', $this->seller->name)
        ->assertJsonPath('data.bank.last4', fn ($v) => strlen($v) === 4);

    expect(json_encode($res->json()))->not->toContain($this->seller->defaultPayoutAccount->getAttributes()['account_number']);
    expect($res->json('data.ads'))->not->toBeEmpty();
});

it('suspends and reinstates, bringing back only the ads the suspension paused', function () {
    $live = Listing::where('user_id', $this->seller->id)->where('status', ListingStatus::Active)->pluck('id');
    $this->seller->createToken('phone');

    Sanctum::actingAs($this->mod);
    $this->postJson("/api/admin/users/{$this->seller->id}/suspend", ['note' => 'Selling fakes'])
        ->assertOk()
        ->assertJsonPath('data.status', 'suspended');
    expect($this->seller->tokens()->count())->toBe(0)
        ->and(Listing::whereIn('id', $live)->where('status', ListingStatus::Active)->count())->toBe(0);

    // While suspended, they also deleted one ad themselves; that one must stay deleted.
    Listing::find($live->first())->delete();

    $this->postJson("/api/admin/users/{$this->seller->id}/reinstate", ['note' => 'Appeal accepted', 'restore_ads' => true])
        ->assertOk()
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('restoredAds', $live->count() - 1)
        ->assertJsonPath('data.history.0.action', 'reinstated')
        ->assertJsonPath('data.history.1.action', 'suspended');

    expect(Notification::sent($this->seller->fresh(), RezlifyEmail::class)->pluck('kind')->all())->toContain('account_suspended', 'account_reinstated');
});

it('protects staff accounts and keeps roles for admins', function () {
    Sanctum::actingAs($this->mod);
    $this->postJson("/api/admin/users/{$this->admin->id}/suspend", ['note' => 'test'])->assertUnprocessable();
    $this->postJson("/api/admin/users/{$this->seller->id}/role", ['role' => 'moderator'])->assertForbidden();

    Sanctum::actingAs($this->admin);
    $this->postJson("/api/admin/users/{$this->seller->id}/role", ['role' => 'moderator'])->assertOk()->assertJsonPath('data.role', 'moderator');
    $this->postJson("/api/admin/users/{$this->admin->id}/role", ['role' => 'user'])->assertUnprocessable();

    Sanctum::actingAs(User::factory()->create()->fresh());
    $this->getJson('/api/admin/users')->assertNotFound();
});
