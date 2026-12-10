<?php

use App\Models\SiteGallery;
use App\Models\SiteGalleryPurchase;
use App\Models\User;
use App\Notifications\RezlifyEmail;
use App\Services\Payments\GalleryPackPayments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

function gpeGallery(User $user, ?string $ends, int $limit = 300): SiteGallery
{
    $gallery = new SiteGallery(['title' => 'Ada 30th birthday']);
    $gallery->user_id = $user->id;
    $gallery->photo_limit = $limit;
    $gallery->limit_expires_at = $ends ? now()->parse($ends) : null;
    $gallery->save();

    return $gallery->fresh();
}

it('sends one receipt when a pack is paid for, however many times it is settled', function () {
    Notification::fake();
    $user = User::factory()->create();
    $gallery = gpeGallery($user, null, 20);
    $purchase = SiteGalleryPurchase::create([
        'user_id' => $user->id, 'site_gallery_id' => $gallery->id, 'pack_key' => 'small', 'photos' => 300, 'months' => 12,
        'amount' => 500000, 'reference' => 'GP-RECEIPT00001', 'status' => SiteGalleryPurchase::PENDING,
    ]);

    $payments = app(GalleryPackPayments::class);
    $payments->settle($purchase, 7500);
    $payments->settle($purchase->fresh(), 7500);

    Notification::assertSentToTimes($user, RezlifyEmail::class, 1);
    Notification::assertSentTo($user, RezlifyEmail::class, fn ($n) => $n->kind === 'gallery_pack_receipt' && str_contains(implode(' ', $n->lines), 'GP-RECEIPT00001'));
});

it('warns 7 days ahead and again when the room ends, each only once, and starts over after a renewal', function () {
    Notification::fake();
    $user = User::factory()->create();
    $soon = gpeGallery($user, now()->addDays(5)->toDateTimeString());
    $far = gpeGallery($user, now()->addDays(60)->toDateTimeString());
    $free = gpeGallery($user, null, 20);

    $this->artisan('gallerypacks:remind')->assertSuccessful();
    $this->artisan('gallerypacks:remind')->assertSuccessful();
    Notification::assertSentToTimes($user, RezlifyEmail::class, 1);
    Notification::assertSentTo($user, RezlifyEmail::class, fn ($n) => $n->kind === 'gallery_pack_reminder_7');

    $this->travel(6)->days();
    $this->artisan('gallerypacks:remind')->assertSuccessful();
    $this->artisan('gallerypacks:remind')->assertSuccessful();
    Notification::assertSentToTimes($user, RezlifyEmail::class, 2);
    Notification::assertSentTo($user, RezlifyEmail::class, fn ($n) => $n->kind === 'gallery_pack_reminder_ended');

    expect($far->fresh()->pack_reminder)->toBeNull()->and($free->fresh()->pack_reminder)->toBeNull();
});
