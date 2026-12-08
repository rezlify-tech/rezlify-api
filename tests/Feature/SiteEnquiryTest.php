<?php

use App\Enums\ShopStatus;
use App\Models\City;
use App\Models\Shop;
use App\Models\SiteEnquiry;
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
    $state = State::first();
    $shop = new Shop([
        'name' => 'Glow Salon', 'description' => 'Hair and nails.', 'kind' => 'shop', 'state_id' => $state->id,
        'city_id' => City::where('state_id', $state->id)->value('id'), 'address' => '3 Market Road',
    ]);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    $this->owner = $shop->user->fresh();

    $this->site = $shop->site()->create(['template_key' => 'blank', 'mode' => 'light', 'title' => 'Glow Salon', 'name' => 'glowsalon']);
    $this->site->pages()->create(['key' => 'home', 'slug' => '', 'title' => 'Home'])->sections()->create(['type' => 'hero', 'variant' => 'a', 'content' => []]);
    $this->site->publish();
});

function enquiry(array $over = []): array
{
    return $over + ['name' => 'Ada Obi', 'phone' => '0803 123 4567', 'service' => 'Braids', 'details' => 'Saturday morning please.'];
}

it('saves an enquiry and emails the owner', function () {
    Notification::fake();

    $this->postJson('/api/sites/glowsalon/enquiries', enquiry(['email' => 'ada@example.com']))->assertCreated();

    $saved = SiteEnquiry::first();
    expect($saved->site_id)->toBe($this->site->id)
        ->and($saved->phone)->toBe('+2348031234567')
        ->and($saved->status)->toBe('new')
        ->and($saved->ip_hash)->not->toBe('127.0.0.1');
    Notification::assertSentTo($this->owner, RezlifyEmail::class);
    Notification::assertSentOnDemandTimes(RezlifyEmail::class, 1);
});

it('does not email the sender when no email was given', function () {
    Notification::fake();
    $this->postJson('/api/sites/glowsalon/enquiries', enquiry())->assertCreated();
    Notification::assertSentOnDemandTimes(RezlifyEmail::class, 0);
});

it('needs a name and a real phone number', function () {
    $this->postJson('/api/sites/glowsalon/enquiries', enquiry(['name' => '']))->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->postJson('/api/sites/glowsalon/enquiries', enquiry(['phone' => '12345']))->assertUnprocessable()->assertJsonValidationErrors('phone');
    expect(SiteEnquiry::count())->toBe(0);
});

it('quietly drops bots that fill the hidden field', function () {
    Notification::fake();
    $this->postJson('/api/sites/glowsalon/enquiries', enquiry(['website' => 'http://spam.example']))->assertCreated();
    expect(SiteEnquiry::count())->toBe(0);
    Notification::assertNothingSent();
});

it('limits how many one sender can send in a day', function () {
    Notification::fake();
    foreach (range(1, 5) as $i) {
        $this->postJson('/api/sites/glowsalon/enquiries', enquiry())->assertCreated();
    }
    $this->postJson('/api/sites/glowsalon/enquiries', enquiry())->assertStatus(429);
    expect(SiteEnquiry::count())->toBe(5);
});

it('only works on published sites', function () {
    $this->site->forceFill(['published' => null])->save();
    $this->postJson('/api/sites/glowsalon/enquiries', enquiry())->assertNotFound();
    $this->postJson('/api/sites/nosuchsite/enquiries', enquiry())->assertNotFound();
});

it('rejects a date in the past', function () {
    $this->postJson('/api/sites/glowsalon/enquiries', enquiry(['wanted_on' => now()->subDays(2)->toDateString()]))->assertUnprocessable()->assertJsonValidationErrors('wanted_on');
});

function otherOwner(): User
{
    $shop = new Shop(['name' => 'Other Shop', 'description' => 'x.', 'kind' => 'shop', 'state_id' => State::first()->id, 'city_id' => City::where('state_id', State::first()->id)->value('id'), 'address' => '9 Road']);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();
    $shop->site()->create(['template_key' => 'blank', 'mode' => 'light', 'title' => 'Other', 'name' => 'othershop']);

    return $shop->user->fresh();
}

it('lets the owner read their enquiries, with counts and unread', function () {
    Notification::fake();
    $this->postJson('/api/sites/glowsalon/enquiries', enquiry(['name' => 'Ada']))->assertCreated();
    $this->postJson('/api/sites/glowsalon/enquiries', enquiry(['name' => 'Bisi']))->assertCreated();
    SiteEnquiry::where('name', 'Ada')->update(['status' => 'won']);

    Sanctum::actingAs($this->owner);
    $this->getJson('/api/me/site/enquiries')->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.name', 'Bisi')
        ->assertJsonPath('data.0.is_new', true)
        ->assertJsonPath('counts.new', 1)
        ->assertJsonPath('counts.won', 1)
        ->assertJsonPath('unread', 2);
    $this->getJson('/api/me/site/enquiries?status=won')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Ada');
});

it('lets the owner mark an enquiry read or move it along', function () {
    Notification::fake();
    $this->postJson('/api/sites/glowsalon/enquiries', enquiry())->assertCreated();
    $id = SiteEnquiry::value('id');

    Sanctum::actingAs($this->owner);
    $this->patchJson("/api/me/site/enquiries/{$id}", ['read' => true])->assertOk()->assertJsonPath('data.is_new', false)->assertJsonPath('data.status', 'new');
    $this->patchJson("/api/me/site/enquiries/{$id}", ['status' => 'contacted'])->assertOk()->assertJsonPath('data.status', 'contacted');
    $this->patchJson("/api/me/site/enquiries/{$id}", ['status' => 'bogus'])->assertUnprocessable();
    expect(SiteEnquiry::first()->status_changed_at)->not->toBeNull();
});

it('keeps one business out of another\'s enquiries', function () {
    Notification::fake();
    $this->postJson('/api/sites/glowsalon/enquiries', enquiry())->assertCreated();
    $id = SiteEnquiry::value('id');

    Sanctum::actingAs(otherOwner());
    $this->getJson('/api/me/site/enquiries')->assertOk()->assertJsonCount(0, 'data');
    $this->patchJson("/api/me/site/enquiries/{$id}", ['status' => 'won'])->assertNotFound();
});

it('needs a sign-in to read enquiries', function () {
    $this->getJson('/api/me/site/enquiries')->assertUnauthorized();
});

it('tells the owner how many enquiries are unread on their site', function () {
    Notification::fake();
    $this->postJson('/api/sites/glowsalon/enquiries', enquiry())->assertCreated();
    $this->postJson('/api/sites/glowsalon/enquiries', enquiry())->assertCreated();

    Sanctum::actingAs($this->owner);
    $this->getJson('/api/me/site')->assertOk()->assertJsonPath('data.new_enquiries', 2);

    $id = SiteEnquiry::value('id');
    $this->patchJson("/api/me/site/enquiries/{$id}", ['read' => true])->assertOk();
    $this->getJson('/api/me/site')->assertOk()->assertJsonPath('data.new_enquiries', 1);
});

function oldEnquiry($test, int $hoursAgo, array $over = []): SiteEnquiry
{
    $e = new SiteEnquiry(['name' => 'Ada Obi', 'phone' => '+2348031234567', 'service' => 'Braids']);
    $e->site_id = $test->site->id;
    $e->forceFill($over + ['created_at' => now()->subHours($hoursAgo), 'updated_at' => now()->subHours($hoursAgo)])->save();

    return $e;
}

it('reminds the owner once about an enquiry nobody has opened', function () {
    Notification::fake();
    oldEnquiry($this, 4);
    oldEnquiry($this, 5);

    $this->artisan('siteenquiries:remind')->assertSuccessful();
    Notification::assertSentToTimes($this->owner, RezlifyEmail::class, 2);

    // A second run sends nothing new.
    $this->artisan('siteenquiries:remind')->assertSuccessful();
    Notification::assertSentToTimes($this->owner, RezlifyEmail::class, 2);
    expect(SiteEnquiry::whereNull('reminded_at')->count())->toBe(0);
});

it('does not remind about fresh, opened, answered or very old enquiries', function () {
    Notification::fake();
    oldEnquiry($this, 1);
    oldEnquiry($this, 5, ['read_at' => now()]);
    oldEnquiry($this, 5, ['status' => 'contacted']);
    oldEnquiry($this, 24 * 3);

    $this->artisan('siteenquiries:remind')->assertSuccessful();
    Notification::assertNothingSent();
});

it('sends no reminders when the admin sets the wait to 0', function () {
    Notification::fake();
    \App\Models\Setting::set('site_enquiry_reminder_hours', '0');
    oldEnquiry($this, 6);

    $this->artisan('siteenquiries:remind')->assertSuccessful();
    Notification::assertNothingSent();
});
