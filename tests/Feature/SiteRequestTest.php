<?php

use App\Enums\ShopStatus;
use App\Enums\UserRole;
use App\Models\City;
use App\Models\Shop;
use App\Models\SiteRequest;
use App\Models\State;
use App\Models\User;
use App\Notifications\RezlifyEmail;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(StateCitySeeder::class);
    Notification::fake();
    config(['rezlify.admin_emails' => ['myrezlify@gmail.com']]);

    $state = State::where('slug', 'lagos')->first() ?? State::first();
    $shop = new Shop([
        'name' => 'Tunde Gadgets',
        'description' => 'Phones, laptops and accessories.',
        'kind' => 'shop',
        'state_id' => $state->id,
        'city_id' => City::where('state_id', $state->id)->value('id'),
        'address' => '3 Computer Village, Ikeja',
    ]);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    $this->shop = $shop;
    $this->owner = $shop->user->fresh();
});

it('takes a custom website request, tells our team and the customer, and staff follow it up', function () {
    $this->getJson('/api/site-requests/options')->assertOk()->assertJsonPath('needs.0.key', 'store');

    $this->postJson('/api/site-requests', ['name' => 'Bisi', 'email' => 'bisi@example.com', 'needs' => [], 'budget' => 'unsure', 'timeline' => 'flexible', 'contact_by' => 'email'])
        ->assertJsonValidationErrors('needs');
    $this->postJson('/api/site-requests', ['name' => 'Bisi', 'email' => 'bisi@example.com', 'needs' => ['store'], 'budget' => 'unsure', 'timeline' => 'flexible', 'contact_by' => 'whatsapp'])
        ->assertJsonValidationErrors('phone');

    Sanctum::actingAs($this->owner);
    $res = $this->postJson('/api/site-requests', [
        'name' => 'Bisi Ade', 'email' => 'Bisi@Example.com', 'phone' => '+234 803 123 4567', 'business_name' => 'Bisi Bakes',
        'needs' => ['store', 'booking', 'store'], 'budget' => '300k_700k', 'timeline' => '1_month',
        'details' => 'Cake orders with delivery dates.', 'contact_by' => 'whatsapp',
    ])->assertCreated()->assertJsonPath('data.reference', 'RZC-000001');

    $request = SiteRequest::first();
    expect($request->email)->toBe('bisi@example.com')
        ->and($request->phone)->toBe('08031234567')
        ->and($request->needs)->toBe(['store', 'booking'])
        ->and($request->shop_id)->toBe($this->shop->id)
        ->and($request->status)->toBe('new');

    Notification::assertSentOnDemand(RezlifyEmail::class, fn ($n, $channels, $notifiable) => $n->kind === 'site_request_admin' && $notifiable->routes['mail'] === 'myrezlify@gmail.com');
    Notification::assertSentOnDemand(RezlifyEmail::class, fn ($n, $channels, $notifiable) => $n->kind === 'site_request_received' && $notifiable->routes['mail'] === 'bisi@example.com');

    // Only staff who review businesses (staff pages don't exist for everyone else).
    $this->getJson('/api/admin/site-requests')->assertNotFound();
    $moderator = User::factory()->create();
    $moderator->forceFill(['role' => UserRole::Moderator])->save();
    Sanctum::actingAs($moderator->fresh());

    $this->getJson('/api/admin/site-requests')->assertOk()
        ->assertJsonPath('data.0.reference', 'RZC-000001')
        ->assertJsonPath('data.0.staff.shop.name', 'Tunde Gadgets')
        ->assertJsonPath('counts.new', 1);
    $this->patchJson("/api/admin/site-requests/{$request->id}", ['status' => 'quoted', 'notes' => 'Sent a quote for ₦450,000.'])->assertOk()
        ->assertJsonPath('data.status', 'quoted')
        ->assertJsonPath('data.staff.notes', 'Sent a quote for ₦450,000.');
    $this->patchJson("/api/admin/site-requests/{$request->id}", ['status' => 'maybe'])->assertJsonValidationErrors('status');
    $this->getJson('/api/admin/site-requests?status=won')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/admin/site-requests?q=bakes')->assertOk()->assertJsonCount(1, 'data');
});
