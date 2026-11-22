<?php

use App\Events\MeetingEnded;
use App\Events\MeetingStarted;
use App\Models\Meeting;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Event::fake([MeetingStarted::class, MeetingEnded::class]);
    $this->host = User::factory()->create(['name' => 'Ada Okafor']);
    $this->guest = User::factory()->create(['name' => 'Bisi Bello']);
});

/** The host starts a meeting; returns its code. */
function meetingStart(): string
{
    Sanctum::actingAs(test()->host);

    return test()->postJson('/api/meetings', ['title' => 'Logo review'])->assertCreated()
        ->assertJsonPath('data.status', 'waiting')
        ->assertJsonPath('data.isHost', true)
        ->assertJsonPath('data.youAreIn', true)
        ->json('data.code');
}

it('starts the clock when the second person joins, and counts the start then', function () {
    $code = meetingStart();
    expect(Meeting::countedToday($this->host->id))->toBe(0);

    Sanctum::actingAs($this->guest);
    $this->getJson("/api/meetings/{$code}")->assertOk()->assertJsonPath('data.title', 'Logo review')->assertJsonPath('data.youAreIn', false);
    $this->postJson("/api/meetings/{$code}/join")->assertOk()
        ->assertJsonPath('data.status', 'live')
        ->assertJsonPath('data.minutes', 35)
        ->assertJsonCount(2, 'data.people')
        ->assertJsonStructure(['iceServers']);

    expect(Meeting::countedToday($this->host->id))->toBe(1);
    expect(Meeting::first()->ends_at->diffInMinutes(now(), true))->toBeGreaterThan(34);
    Event::assertDispatched(MeetingStarted::class);
});

it('lets each account start one meeting a day, but join others freely', function () {
    $code = meetingStart();
    Sanctum::actingAs($this->guest);
    $this->postJson("/api/meetings/{$code}/join")->assertOk();

    // The host's start is used: ending it doesn't give it back.
    Sanctum::actingAs($this->host);
    $this->postJson("/api/meetings/{$code}/end")->assertOk();
    $this->postJson('/api/meetings')->assertStatus(429);
    $this->getJson('/api/meetings/today')->assertOk()->assertJsonPath('data.canStart', false)->assertJsonPath('data.used', 1);

    // The guest joined someone else's: they can still start their own.
    Sanctum::actingAs($this->guest);
    $this->postJson('/api/meetings')->assertCreated();

    // A new day, a new start (midnight in Lagos).
    $this->travelTo(now('Africa/Lagos')->addDay()->startOfDay()->addHour());
    Sanctum::actingAs($this->host);
    $this->postJson('/api/meetings')->assertCreated();
});

it('does not count a start that nobody joins, and closes it after a while', function () {
    $code = meetingStart();

    // Starting again gives back the same open meeting.
    $this->postJson('/api/meetings')->assertOk()->assertJsonPath('data.code', $code);

    $this->travel(Meeting::WAIT_MINUTES + 1)->minutes();
    $this->artisan('meetings:close')->assertSuccessful();
    expect(Meeting::first()->status)->toBe('ended')->and(Meeting::first()->end_reason)->toBe('unused');

    // Not counted, so they can start another today.
    $this->postJson('/api/meetings')->assertCreated();
});

it('ends for everyone when time runs out', function () {
    $code = meetingStart();
    Sanctum::actingAs($this->guest);
    $this->postJson("/api/meetings/{$code}/join")->assertOk();

    $this->travel(36)->minutes();
    $this->artisan('meetings:close')->assertSuccessful();
    expect(Meeting::first()->end_reason)->toBe('time');
    Event::assertDispatched(MeetingEnded::class);
    $this->postJson("/api/meetings/{$code}/join")->assertStatus(410);
});

it('holds up to 4 people, and lets someone rejoin after dropping', function () {
    $code = meetingStart();
    $dropped = null;
    foreach (range(1, 3) as $i) {
        $dropped = User::factory()->create();
        Sanctum::actingAs($dropped);
        $this->postJson("/api/meetings/{$code}/join")->assertOk();
    }

    Sanctum::actingAs($this->guest);
    $this->postJson("/api/meetings/{$code}/join")->assertStatus(409);

    // Someone leaves and rejoins: fine, and it's still one start for the host.
    Sanctum::actingAs($dropped);
    $this->postJson("/api/meetings/{$code}/leave")->assertOk();
    $this->postJson("/api/meetings/{$code}/join")->assertOk();
    expect(Meeting::countedToday($this->host->id))->toBe(1);
});

it('only lets the host end it for everyone', function () {
    $code = meetingStart();
    Sanctum::actingAs($this->guest);
    $this->postJson("/api/meetings/{$code}/join")->assertOk();
    $this->postJson("/api/meetings/{$code}/end")->assertForbidden();
});

it('follows the admin settings', function () {
    Setting::set('meeting_minutes', 20);
    Setting::set('meetings_per_day', 0);
    Sanctum::actingAs($this->host);
    $this->postJson('/api/meetings')->assertForbidden();

    Setting::set('meetings_per_day', 2);
    $code = $this->postJson('/api/meetings')->assertCreated()->assertJsonPath('data.minutes', 20)->json('data.code');
    Sanctum::actingAs($this->guest);
    $this->postJson("/api/meetings/{$code}/join")->assertOk();
    Sanctum::actingAs($this->host);
    $this->postJson("/api/meetings/{$code}/end")->assertOk();
    $this->postJson('/api/meetings')->assertCreated();
});
