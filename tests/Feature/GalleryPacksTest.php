<?php

use App\Models\SiteGallery;
use App\Models\SiteGalleryPurchase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
    config(['services.paystack.secret_key' => 'sk_test_gallery', 'services.paystack.base_url' => 'https://api.paystack.co']);
    $this->owner = User::factory()->create();
    Sanctum::actingAs($this->owner);
    $this->gallery = gpGallery($this->owner);
});

function gpGallery(User $user, string $title = 'Ada 30th birthday'): SiteGallery
{
    $gallery = new SiteGallery(['title' => $title]);
    $gallery->user_id = $user->id;
    $gallery->save();

    return $gallery->fresh();
}

function gpFakePaystack(string $status = 'success', int $amount = 500000): void
{
    Http::fake([
        '*/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/abc123', 'reference' => 'x']]),
        '*/transaction/verify/*' => Http::response(['status' => true, 'data' => ['status' => $status, 'amount' => $amount, 'currency' => 'NGN', 'fees' => 7500]]),
    ]);
}

function gpStartPack($t, int $galleryId, string $pack = 'small'): string
{
    return $t->postJson("/api/me/site/galleries/$galleryId/packs", ['pack' => $pack])->assertCreated()->json('data.reference');
}

it('lists the packs with their sizes, prices and how long they last', function () {
    $d = $this->getJson('/api/me/site/gallery-packs')->assertOk()->json('data');

    expect($d['free_photos'])->toBe(20)
        ->and($d['months'])->toBe(12)
        ->and($d['enabled'])->toBeTrue()
        ->and(collect($d['packs'])->map(fn ($p) => [$p['key'], $p['photos'], $p['price']])->all())
        ->toBe([['small', 300, 5000], ['medium', 1000, 12000], ['large', 3000, 30000]]);
});

it('starts a payment for one project and records it as waiting', function () {
    gpFakePaystack();

    $reference = gpStartPack($this, $this->gallery->id, 'medium');

    $p = SiteGalleryPurchase::where('reference', $reference)->firstOrFail();
    expect($reference)->toStartWith('GP-')
        ->and($p->status)->toBe('pending')
        ->and($p->amount)->toBe(1200000)
        ->and($p->photos)->toBe(1000)
        ->and($p->site_gallery_id)->toBe($this->gallery->id);

    Http::assertSent(fn ($r) => str_contains($r->url(), '/transaction/initialize') && $r['amount'] === 1200000 && $r['reference'] === $reference);
    expect($this->gallery->fresh()->effectiveLimit())->toBe(20);
});

it('only sells a real pack, to the owner of the project, and only when payments are on', function () {
    gpFakePaystack();

    $this->postJson("/api/me/site/galleries/{$this->gallery->id}/packs", ['pack' => 'huge'])->assertStatus(422)->assertJsonValidationErrors('pack');

    $other = gpGallery(User::factory()->create(), 'Not mine');
    $this->postJson("/api/me/site/galleries/{$other->id}/packs", ['pack' => 'small'])->assertNotFound();

    config(['services.paystack.secret_key' => '']);
    $this->postJson("/api/me/site/galleries/{$this->gallery->id}/packs", ['pack' => 'small'])->assertStatus(503);
    expect(SiteGalleryPurchase::count())->toBe(0);
});

it('gives the room once Paystack confirms the money, and only once', function () {
    gpFakePaystack();
    $reference = gpStartPack($this, $this->gallery->id);

    $res = $this->postJson("/api/me/site/gallery-packs/$reference/check")->assertOk()->json('data');
    expect($res['paid'])->toBeTrue()
        ->and($res['gallery']['photo_limit'])->toBe(300)
        ->and($res['gallery']['pack_expires_at'])->not->toBeNull();

    $g = $this->gallery->fresh();
    $until = now()->addMonthsNoOverflow(12)->toDateString();
    expect($g->photo_limit)->toBe(300)->and($g->limit_expires_at->toDateString())->toBe($until);

    $this->postJson("/api/me/site/gallery-packs/$reference/check")->assertOk();
    expect($this->gallery->fresh()->limit_expires_at->toDateString())->toBe($until)
        ->and(SiteGalleryPurchase::where('reference', $reference)->value('fees'))->toBe(7500);
});

it('lets more pictures in after paying', function () {
    foreach (range(0, 19) as $i) {
        $this->gallery->photos()->create(['path' => "p$i.jpg", 'position' => $i]);
    }
    $add = fn () => $this->postJson("/api/me/site/galleries/{$this->gallery->id}/photos", ['photo' => UploadedFile::fake()->image('a.jpg', 1200, 800)]);

    $add()->assertStatus(422)->assertJsonValidationErrors('photo');

    gpFakePaystack();
    $this->postJson('/api/me/site/gallery-packs/'.gpStartPack($this, $this->gallery->id).'/check')->assertOk();

    $add()->assertCreated();
});

it('gives nothing when the payment failed, was left unpaid or was for too little', function () {
    foreach ([['abandoned', 500000], ['failed', 500000], ['success', 100000]] as [$status, $amount]) {
        gpFakePaystack($status, $amount);
        $reference = gpStartPack($this, $this->gallery->id);

        $this->postJson("/api/me/site/gallery-packs/$reference/check")->assertOk()->assertJsonPath('data.paid', false);
        expect(SiteGalleryPurchase::where('reference', $reference)->value('status'))->toBe('pending');
    }

    expect($this->gallery->fresh()->effectiveLimit())->toBe(20)->and($this->gallery->fresh()->limit_expires_at)->toBeNull();
});

it('does not let someone confirm another person\'s payment', function () {
    gpFakePaystack();
    $reference = gpStartPack($this, $this->gallery->id);

    Sanctum::actingAs(User::factory()->create());
    $this->postJson("/api/me/site/gallery-packs/$reference/check")->assertNotFound();
});

it('adds on to a pack that is still running, and keeps the larger size', function () {
    gpFakePaystack('success', 1200000);
    $this->postJson('/api/me/site/gallery-packs/'.gpStartPack($this, $this->gallery->id, 'medium').'/check')->assertOk();
    $first = $this->gallery->fresh()->limit_expires_at->copy();

    gpFakePaystack('success', 500000);
    $this->postJson('/api/me/site/gallery-packs/'.gpStartPack($this, $this->gallery->id, 'small').'/check')->assertOk();

    $g = $this->gallery->fresh();
    expect($g->photo_limit)->toBe(1000)
        ->and($g->limit_expires_at->toDateString())->toBe($first->addMonthsNoOverflow(12)->toDateString());
});

it('goes back to the free size when the pack ends, but keeps the pictures and the client link', function () {
    foreach (range(0, 24) as $i) {
        $this->gallery->photos()->create(['path' => "p$i.jpg", 'position' => $i]);
    }
    $this->gallery->forceFill(['photo_limit' => 300, 'limit_expires_at' => now()->subDay()])->save();

    $mine = $this->getJson("/api/me/site/galleries/{$this->gallery->id}")->assertOk()->json('data');
    expect($mine['photo_limit'])->toBe(20)->and($mine['pack_expired'])->toBeTrue()->and($mine['photo_count'])->toBe(25);

    $this->postJson("/api/me/site/galleries/{$this->gallery->id}/photos", ['photo' => UploadedFile::fake()->image('a.jpg', 1200, 800)])->assertStatus(422);
    $this->getJson("/api/galleries/{$this->gallery->token}")->assertOk()->assertJsonCount(25, 'data.photos');
});

it('gives the room when Paystack tells us itself, with a genuine signature', function () {
    gpFakePaystack();
    $reference = gpStartPack($this, $this->gallery->id);

    $body = json_encode(['event' => 'charge.success', 'data' => ['reference' => $reference]]);
    $call = fn (string $sig) => $this->call('POST', '/api/webhooks/paystack', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => $sig], $body);

    $call('not-a-real-signature')->assertStatus(401);
    expect($this->gallery->fresh()->effectiveLimit())->toBe(20);

    $call(hash_hmac('sha512', $body, 'sk_test_gallery'))->assertOk();
    expect($this->gallery->fresh()->effectiveLimit())->toBe(300);
});
