<?php

use App\Models\Shop;
use App\Models\User;
use App\Notifications\RezlifyEmail;
use Database\Seeders\CategorySeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([StateCitySeeder::class, CategorySeeder::class]);
    config(['rezlify.listings.disk' => 'public', 'rezlify.admin_emails' => ['myrezlify@gmail.com', 'ops@rezlify.com']]);
    Storage::fake('public');
    Storage::fake('local');
    Notification::fake();
    $this->owner = User::factory()->create()->fresh();
    Sanctum::actingAs($this->owner);
});

function shopApplication(array $overrides = []): array
{
    return array_merge([
        'name' => 'Mama Tee Fabrics',
        'description' => 'Quality Ankara, lace and aso-oke fabrics at good prices. We also sew on request.',
        'categories' => ['fashion-beauty'],
        'state' => 'ondo',
        'city' => 'Akure',
        'address' => '12 Oba Adesida Road, Akure',
        'landmark' => 'Opposite First Bank',
        'latitude' => '7.2526',
        'longitude' => '5.1931',
        'opening_hours' => 'Mon–Sat, 8am–7pm',
        'photos' => [
            UploadedFile::fake()->image('front.jpg', 1200, 900),
            UploadedFile::fake()->image('inside.jpg', 1200, 900),
            UploadedFile::fake()->image('shelf.jpg', 1200, 900),
        ],
        'cover' => 1,
        'storefront' => 0,
    ], $overrides);
}

function applyForBusiness(array $overrides = []): \Illuminate\Testing\TestResponse
{
    return test()->post('/api/me/business', shopApplication($overrides), ['Accept' => 'application/json']);
}

it('lets someone apply for a business account and tells every admin', function () {
    applyForBusiness()
        ->assertCreated()
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.name', 'Mama Tee Fabrics')
        ->assertJsonPath('data.city', 'Akure');

    $shop = Shop::first();
    expect($shop->photos)->toHaveCount(3)
        ->and($shop->photos->firstWhere('is_cover', true)->sort_order)->toBe(1)
        ->and($shop->photos->firstWhere('is_storefront', true)->sort_order)->toBe(0)
        ->and($shop->latitude)->toBe(7.2526);

    Notification::assertSentOnDemand(RezlifyEmail::class, fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === 'myrezlify@gmail.com' && $n->kind === 'business_applied_admin');
    Notification::assertSentOnDemand(RezlifyEmail::class, fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === 'ops@rezlify.com');
    Notification::assertSentTo($this->owner, RezlifyEmail::class, fn ($n) => $n->kind === 'business_applied');

    $this->getJson('/api/me/business')->assertOk()
        ->assertJsonPath('data.shop.status', 'pending')
        ->assertJsonPath('data.pricing.feeNaira', 10000)
        ->assertJsonPath('data.pricing.trialMonths', 6);
});

it('needs 3 to 10 photos with a cover and a storefront', function () {
    applyForBusiness(['photos' => [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.jpg')]])
        ->assertJsonValidationErrors(['photos']);

    applyForBusiness(['cover' => 7])->assertJsonValidationErrors(['cover']);
});

it('keeps the CAC document private and needs it with a CAC number', function () {
    applyForBusiness(['cac_number' => 'RC 1234567'])->assertJsonValidationErrors(['cac_document']);

    applyForBusiness([
        'cac_number' => 'rc1234567',
        'cac_document' => UploadedFile::fake()->create('cac.pdf', 300, 'application/pdf'),
    ])->assertCreated()->assertJsonPath('data.hasCacDocument', true)->assertJsonPath('data.cacVerified', false);

    $shop = Shop::first();
    Storage::disk('local')->assertExists($shop->cac_document_path);
    Storage::disk('public')->assertMissing($shop->cac_document_path);
});

it("won't take a second request while one is being reviewed", function () {
    applyForBusiness()->assertCreated();
    applyForBusiness()->assertStatus(409);
});

it('lets a rejected business fix things and apply again', function () {
    applyForBusiness()->assertCreated();
    Shop::first()->forceFill(['status' => 'rejected', 'rejection_reason' => 'The storefront photo is blurry.'])->save();

    applyForBusiness(['address' => '14 Oba Adesida Road, Akure'])->assertCreated()->assertJsonPath('data.status', 'pending');

    expect(Shop::count())->toBe(1)
        ->and(Shop::first()->rejection_reason)->toBeNull()
        ->and(Shop::first()->photos)->toHaveCount(3);
});

it('stops two businesses using the same name', function () {
    applyForBusiness()->assertCreated();

    Sanctum::actingAs(User::factory()->create()->fresh());
    applyForBusiness(['name' => 'mama tee fabrics'])->assertJsonValidationErrors(['name']);
});
