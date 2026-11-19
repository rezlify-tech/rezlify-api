<?php

use App\Enums\UserRole;
use App\Models\Listing;
use App\Models\Shop;
use App\Models\User;
use App\Notifications\RezlifyEmail;
use Database\Seeders\CategorySeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([StateCitySeeder::class, CategorySeeder::class]);
    \App\Models\Setting::set('business_subscriptions', 'on'); // approval starts the free months
    config(['rezlify.listings.disk' => 'public']);
    Storage::fake('public');
    Storage::fake('local');
    Notification::fake();

    $this->owner = User::factory()->create()->fresh();
    Sanctum::actingAs($this->owner);
    $this->post('/api/me/business', [
        'name' => 'Mama Tee Fabrics',
        'description' => 'Quality Ankara, lace and aso-oke fabrics at good prices. We also sew on request.',
        'categories' => ['fashion-beauty'],
        'state' => 'ondo',
        'city' => 'Akure',
        'address' => '12 Oba Adesida Road, Akure',
        'cac_number' => 'BN 1234567',
        'cac_document' => UploadedFile::fake()->create('cac.pdf', 200, 'application/pdf'),
        'photos' => [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.jpg'), UploadedFile::fake()->image('c.jpg')],
        'cover' => 0,
        'storefront' => 1,
    ], ['Accept' => 'application/json'])->assertCreated();
    $this->shop = Shop::first();

    $this->moderator = User::factory()->create();
    $this->moderator->forceFill(['role' => UserRole::Moderator])->save();
});

it('lists requests for staff only', function () {
    $this->getJson('/api/admin/businesses')->assertNotFound(); // the owner isn't staff

    Sanctum::actingAs($this->moderator);
    $this->getJson('/api/admin/businesses?status=pending')->assertOk()
        ->assertJsonPath('data.0.name', 'Mama Tee Fabrics')
        ->assertJsonPath('data.0.owner.email', $this->owner->email)
        ->assertJsonPath('data.0.hasCacDocument', true)
        ->assertJsonPath('meta.counts.pending', 1);

    $this->get("/api/admin/businesses/{$this->shop->id}/cac-document")->assertOk();
});

it('approves a business: free months start, ads join the shop, owner is told', function () {
    \App\Models\Setting::set('business_trial_months', 6);
    $this->post('/api/listings', [
        'category' => 'mens-fashion',
        'title' => 'Ankara fabric, 6 yards',
        'description' => 'Bright Ankara print, 6 yards, good quality cotton. Pick up at our shop.',
        'condition' => 'brand_new',
        'price' => '15000',
        'quantity' => '5',
        'state' => 'ondo',
        'city' => 'Akure',
        'delivery' => ['meetup'],
        'specs' => ['type' => 'Clothing', 'item' => 'Other', 'size' => 'L'],
        'photos' => [UploadedFile::fake()->image('f.jpg')],
    ], ['Accept' => 'application/json'])->assertCreated();
    $ad = Listing::first();

    Sanctum::actingAs($this->moderator);
    $this->postJson("/api/admin/businesses/{$this->shop->id}/approve", ['cac_verified' => true])
        ->assertOk()
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.cacVerified', true);

    $shop = $this->shop->fresh();
    expect($shop->subscription_ends_at->isSameDay(now()->addMonths(6)))->toBeTrue()
        ->and($ad->fresh()->shop_id)->toBe($shop->id);
    Notification::assertSentTo($this->owner, RezlifyEmail::class, fn ($n) => $n->kind === 'business_approved');
});

it('rejects with a reason the owner sees', function () {
    Sanctum::actingAs($this->moderator);
    $this->postJson("/api/admin/businesses/{$this->shop->id}/reject", ['reason' => 'short'])->assertJsonValidationErrors(['reason']);
    $this->postJson("/api/admin/businesses/{$this->shop->id}/reject", ['reason' => 'The storefront photo is too blurry to read the signboard.'])
        ->assertOk()->assertJsonPath('data.status', 'rejected');

    Notification::assertSentTo($this->owner, RezlifyEmail::class, fn ($n) => $n->kind === 'business_rejected');

    Sanctum::actingAs($this->owner);
    $this->getJson('/api/me/business')->assertJsonPath('data.shop.rejectionReason', 'The storefront photo is too blurry to read the signboard.');
});

it('suspends and reinstates an active business', function () {
    Sanctum::actingAs($this->moderator);
    $this->postJson("/api/admin/businesses/{$this->shop->id}/approve")->assertOk();
    $this->postJson("/api/admin/businesses/{$this->shop->id}/suspend", ['reason' => 'Several buyers reported fake goods.'])
        ->assertOk()->assertJsonPath('data.status', 'suspended');
    $this->postJson("/api/admin/businesses/{$this->shop->id}/reinstate")->assertOk()->assertJsonPath('data.status', 'active');
});
