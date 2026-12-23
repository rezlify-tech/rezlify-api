<?php

use App\Models\User;
use App\Support\ImageStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('lets the organiser choose when the flyer shows and remove a picture', function () {
    Storage::fake(ImageStore::disk());
    Sanctum::actingAs(User::factory()->create(['email_verified_at' => now()]));
    $event = $this->postJson('/api/me/events', ['title' => 'Faith and Work', 'tickets' => [['name' => 'Regular', 'price_naira' => 0]]])
        ->assertCreated()->assertJsonPath('data.flyer_when', 'after')->json('data');

    $this->patchJson("/api/me/events/{$event['id']}", ['flyer_on' => true, 'flyer_when' => 'both', 'status' => 'open'])->assertOk();
    $this->getJson("/api/events/{$event['slug']}")->assertOk()->assertJsonPath('data.flyer_when', 'both');

    $this->post("/api/me/events/{$event['id']}/images", ['kind' => 'banner', 'photo' => UploadedFile::fake()->image('head.jpg', 600, 800)], ['Accept' => 'application/json'])->assertOk();
    $this->deleteJson("/api/me/events/{$event['id']}/images/banner")->assertOk()->assertJsonPath('data.banner_url', null);
});
