<?php

use App\Enums\ShopStatus;
use App\Models\Booking;
use App\Models\BookingDelivery;
use App\Models\City;
use App\Models\PayoutAccount;
use App\Models\Shop;
use App\Models\State;
use App\Models\User;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** An approved designer who works online and can be paid. */
function deliveryDesigner(): Shop
{
    $state = State::where('slug', 'lagos')->first() ?? State::first();
    $owner = User::factory()->create(['name' => 'Ada Okafor']);
    $owner->forceFill(['verified_at' => now()])->save();
    $account = new PayoutAccount([
        'bank_code' => '090110',
        'bank_name' => 'VFD Microfinance Bank',
        'account_number' => '1012345671',
        'account_name' => 'ADA OKAFOR',
        'is_default' => true,
    ]);
    $account->user_id = $owner->id;
    $account->forceFill(['verified_at' => now()])->save();

    $shop = new Shop([
        'name' => 'Ada Designs',
        'description' => 'Logos, flyers and brand kits for small businesses.',
        'kind' => 'professional',
        'trade' => 'graphic-designer',
        'service_modes' => ['online'],
        'state_id' => $state->id,
        'city_id' => City::where('state_id', $state->id)->value('id'),
        'address' => '12 Allen Avenue, Ikeja',
    ]);
    $shop->user_id = $owner->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now(), 'services_status' => 'active'])->save();

    return $shop;
}

/** Booked, quoted with terms ($revisions rounds of changes), agreed and paid. Leaves the designer signed in. */
function deliveryPaidBooking(?int $revisions = 1): string
{
    Sanctum::actingAs(test()->customer);
    $id = test()->post('/api/shops/'.test()->shop->slug.'/bookings', [
        'trade' => 'graphic-designer',
        'mode' => 'online',
        'when' => now('Africa/Lagos')->addDays(14)->format('Y-m-d'),
        'note' => 'A logo and flyer for my new bakery, warm colours, simple and modern.',
        'details' => ['budget' => '₦20,000 – ₦50,000'],
    ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

    Sanctum::actingAs(test()->designer);
    test()->postJson("/api/bookings/{$id}/accept", ['reply' => 'Happy to help.'])->assertOk();
    test()->postJson("/api/bookings/{$id}/invoice", [
        'items' => [['label' => 'Logo and flyer', 'amount' => 40000]],
        'terms' => [
            'scope' => 'A logo and one A5 flyer for Sweet Crumbs bakery.',
            'deliverables' => ['Logo in PNG and SVG', 'A5 flyer PDF'],
            'due_on' => now('Africa/Lagos')->addDays(10)->format('Y-m-d'),
            'revisions' => $revisions,
        ],
    ])->assertOk();

    Sanctum::actingAs(test()->customer);
    test()->postJson("/api/bookings/{$id}/pay", ['accept_terms' => true])->assertOk();
    test()->postJson("/api/bookings/{$id}/simulate-payment")->assertOk();

    Sanctum::actingAs(test()->designer);

    return $id;
}

/** Uploads a file the way the website does: a signed link, then straight to the API. Returns its id. */
function deliveryUpload(string $id, UploadedFile $file): int
{
    $url = test()->postJson("/api/bookings/{$id}/upload-url")->assertOk()->json('data.url');

    return test()->post($url, ['file' => $file], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
}

beforeEach(function () {
    config(['rezlify.payments.provider' => 'fake', 'rezlify.payments.fake_transfers_fail' => false]);
    $this->seed(StateCitySeeder::class);
    Notification::fake();
    Storage::fake('public');
    Storage::fake('local');
    config(['rezlify.listings.disk' => 'public']);

    $this->shop = deliveryDesigner();
    $this->designer = $this->shop->user->fresh();
    $this->customer = User::factory()->create(['name' => 'Bisi Bello'])->fresh();
});

it('lets the provider hand over files and links, which starts the clock', function () {
    $id = deliveryPaidBooking();

    $logo = deliveryUpload($id, UploadedFile::fake()->create('Logo final.svg', 40, 'image/svg+xml'));
    $flyer = deliveryUpload($id, UploadedFile::fake()->create('flyer.pdf', 300, 'application/pdf'));

    $res = $this->postJson("/api/bookings/{$id}/deliveries", [
        'message' => 'Here are your logo files and the flyer.',
        'links' => ['drive.google.com/drive/folders/abc123'],
        'file_ids' => [$logo, $flyer],
    ]);
    $res->assertOk()
        ->assertJsonPath('data.deliveries.0.number', 1)
        ->assertJsonPath('data.deliveries.0.status', 'submitted')
        ->assertJsonPath('data.deliveries.0.links.0', 'https://drive.google.com/drive/folders/abc123')
        ->assertJsonPath('data.deliveries.0.files.0.name', 'Logo final.svg')
        ->assertJsonPath('data.can.deliver', false);

    $b = Booking::find($id);
    expect($b->done_at)->not->toBeNull()->and($b->release_at)->not->toBeNull();

    // Both sides can download; nobody else.
    $file = BookingDelivery::first()->files()->first();
    $url = "/api/bookings/{$id}/deliveries/{$file->booking_delivery_id}/files/{$file->id}";
    $this->get($url)->assertOk()->assertDownload('Logo final.svg');
    Sanctum::actingAs($this->customer);
    $this->get($url)->assertOk();
    Sanctum::actingAs(User::factory()->create());
    $this->get($url)->assertNotFound();

    // The booking's signed link downloads straight from the API, for 2 hours.
    $signed = $res->json('data.deliveries.0.files.0.url');
    $this->get($signed)->assertOk()->assertDownload('Logo final.svg');
    $this->get($signed.'0')->assertForbidden();
    $this->travel(3)->hours();
    $this->get($signed)->assertForbidden();
});

it('needs a file or a link, and refuses unsupported files', function () {
    $id = deliveryPaidBooking();

    $this->postJson("/api/bookings/{$id}/deliveries", ['message' => 'Done!'])->assertStatus(422);

    $url = $this->postJson("/api/bookings/{$id}/upload-url")->assertOk()->json('data.url');
    $this->post($url, ['file' => UploadedFile::fake()->create('setup.exe', 10)], ['Accept' => 'application/json'])->assertJsonValidationErrors('file');
    expect(BookingDelivery::count())->toBe(0);
});

it('only accepts uploads with a valid signed link, and only for the provider', function () {
    $id = deliveryPaidBooking();
    $url = $this->postJson("/api/bookings/{$id}/upload-url")->assertOk()->json('data.url');

    // Tampered or expired links are refused.
    $this->post($url.'x', ['file' => UploadedFile::fake()->create('a.pdf', 10)], ['Accept' => 'application/json'])->assertForbidden();
    $this->travel(31)->minutes();
    $this->post($url, ['file' => UploadedFile::fake()->create('a.pdf', 10)], ['Accept' => 'application/json'])->assertForbidden();

    // The customer can't get an upload link.
    Sanctum::actingAs($this->customer);
    $this->postJson("/api/bookings/{$id}/upload-url")->assertForbidden();
});

it('clears uploads that were never handed over', function () {
    $id = deliveryPaidBooking();
    deliveryUpload($id, UploadedFile::fake()->create('draft.pdf', 10));
    expect(\App\Models\BookingDeliveryFile::count())->toBe(1);

    $this->travel(25)->hours();
    $this->artisan('bookings:clear-uploads')->assertSuccessful();
    expect(\App\Models\BookingDeliveryFile::count())->toBe(0);
});

it('lets the customer ask for changes within the agreed rounds, and stops the clock', function () {
    $id = deliveryPaidBooking(revisions: 1);
    $this->postJson("/api/bookings/{$id}/deliveries", ['links' => ['https://www.figma.com/file/xyz']])->assertOk();

    Sanctum::actingAs($this->customer);
    $this->postJson("/api/bookings/{$id}/changes", ['message' => 'Please make the brown warmer and the text bigger.'])->assertOk()
        ->assertJsonPath('data.deliveries.0.status', 'changes_requested')
        ->assertJsonPath('data.changes.used', 1)
        ->assertJsonPath('data.changes.allowed', 1)
        ->assertJsonPath('data.can.requestChanges', false);
    expect(Booking::find($id)->release_at)->toBeNull();

    Sanctum::actingAs($this->designer);
    $this->postJson("/api/bookings/{$id}/deliveries", ['links' => ['https://www.figma.com/file/xyz2']])->assertOk()
        ->assertJsonPath('data.deliveries.1.number', 2);

    // The one round of changes is used up.
    Sanctum::actingAs($this->customer);
    $this->postJson("/api/bookings/{$id}/changes", ['message' => 'One more change to the colours please.'])->assertStatus(422);

    // Accepting pays the provider and marks the work accepted.
    $this->postJson("/api/bookings/{$id}/confirm")->assertOk()->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.deliveries.1.status', 'accepted');
});

it('does not take changes when the agreement includes none', function () {
    $id = deliveryPaidBooking(revisions: 0);
    $this->postJson("/api/bookings/{$id}/deliveries", ['links' => ['https://example.com/site']])->assertOk();

    Sanctum::actingAs($this->customer);
    $this->postJson("/api/bookings/{$id}/changes", ['message' => 'Please change the header colour.'])->assertStatus(422);
});

it('only lets the provider hand over once, until changes are asked for', function () {
    $id = deliveryPaidBooking();
    $this->postJson("/api/bookings/{$id}/deliveries", ['links' => ['https://example.com/a']])->assertOk();
    $this->postJson("/api/bookings/{$id}/deliveries", ['links' => ['https://example.com/b']])->assertStatus(409);

    Sanctum::actingAs($this->customer);
    $this->postJson("/api/bookings/{$id}/deliveries", ['links' => ['https://example.com/c']])->assertStatus(403);
});
