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

it('starts the clock when the second person joins', function () {
    $code = meetingStart();
    expect(Meeting::minutesLeftToday($this->host->id))->toBe(35);

    Sanctum::actingAs($this->guest);
    $this->getJson("/api/meetings/{$code}")->assertOk()->assertJsonPath('data.title', 'Logo review')->assertJsonPath('data.youAreIn', false);
    $this->postJson("/api/meetings/{$code}/join")->assertOk()
        ->assertJsonPath('data.status', 'live')
        ->assertJsonPath('data.minutes', 35)
        ->assertJsonCount(2, 'data.people')
        ->assertJsonStructure(['iceServers']);

    expect(Meeting::first()->ends_at->diffInMinutes(now(), true))->toBeGreaterThan(34);
    Event::assertDispatched(MeetingStarted::class);
});

it('gives each account 35 minutes of meetings a day, so an early end leaves time for another', function () {
    // Mid-morning, so moving the clock on never crosses midnight (when the daily time resets).
    $this->travelTo(now('Africa/Lagos')->setTime(10, 0)->utc());
    $code = meetingStart();
    Sanctum::actingAs($this->guest);
    $this->postJson("/api/meetings/{$code}/join")->assertOk();

    // 10 minutes in, the host ends it: 25 minutes are left for today.
    $this->travel(10)->minutes();
    Sanctum::actingAs($this->host);
    $this->postJson("/api/meetings/{$code}/end")->assertOk();
    $this->getJson('/api/meetings/today')->assertOk()->assertJsonPath('data.canStart', true)->assertJsonPath('data.minutesLeft', 25);

    // The next meeting gets the 25 minutes left.
    $second = $this->postJson('/api/meetings')->assertCreated()->json('data.code');
    Sanctum::actingAs($this->guest);
    $this->postJson("/api/meetings/{$second}/join")->assertOk()->assertJsonPath('data.minutes', 25);

    // Used up: no more today. The guest's own time is untouched.
    $this->travel(26)->minutes();
    $this->artisan('meetings:close')->assertSuccessful();
    Sanctum::actingAs($this->host);
    $this->postJson('/api/meetings')->assertStatus(429);
    $this->getJson('/api/meetings/today')->assertJsonPath('data.canStart', false)->assertJsonPath('data.minutesLeft', 0);
    Sanctum::actingAs($this->guest);
    $this->postJson('/api/meetings')->assertCreated();

    // A new day, a new 35 minutes (midnight in Lagos).
    $this->travelTo(now('Africa/Lagos')->addDay()->startOfDay()->addHour());
    Sanctum::actingAs($this->host);
    $this->getJson('/api/meetings/today')->assertJsonPath('data.minutesLeft', 35);
});

it('does not use any time while nobody has joined, and closes it after a while', function () {
    $code = meetingStart();

    // Starting again gives back the same open meeting.
    $this->postJson('/api/meetings')->assertOk()->assertJsonPath('data.code', $code);

    $this->travel(Meeting::WAIT_MINUTES + 1)->minutes();
    $this->artisan('meetings:close')->assertSuccessful();
    expect(Meeting::first()->status)->toBe('ended')->and(Meeting::first()->end_reason)->toBe('unused');
    expect(Meeting::minutesLeftToday($this->host->id))->toBe(35);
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

    // Someone already in joins again (another tab or after a drop): still one seat.
    Sanctum::actingAs($dropped);
    $this->postJson("/api/meetings/{$code}/join")->assertOk()->assertJsonCount(4, 'data.people');
    $this->postJson("/api/meetings/{$code}/leave")->assertOk();
    $this->postJson("/api/meetings/{$code}/join")->assertOk();
});

it('only lets the host end it for everyone', function () {
    $code = meetingStart();
    Sanctum::actingAs($this->guest);
    $this->postJson("/api/meetings/{$code}/join")->assertOk();
    $this->postJson("/api/meetings/{$code}/end")->assertForbidden();
});

it('follows the admin settings', function () {
    Setting::set('meetings', 'off');
    Sanctum::actingAs($this->host);
    $this->postJson('/api/meetings')->assertForbidden();

    Setting::set('meetings', 'on');
    Setting::set('meeting_minutes', 20);
    $code = $this->postJson('/api/meetings')->assertCreated()->assertJsonPath('data.minutes', 20)->json('data.code');
    Sanctum::actingAs($this->guest);
    $this->postJson("/api/meetings/{$code}/join")->assertOk()->assertJsonPath('data.minutes', 20);
});

it('lists the meetings you started or joined', function () {
    $code = meetingStart();
    Sanctum::actingAs($this->guest);
    $this->postJson("/api/meetings/{$code}/join")->assertOk();
    $this->travel(5)->minutes();

    $this->getJson('/api/meetings/recent')->assertOk()
        ->assertJsonPath('data.0.code', $code)
        ->assertJsonPath('data.0.isHost', false)
        ->assertJsonPath('data.0.status', 'live')
        ->assertJsonCount(2, 'data.0.people');

    Sanctum::actingAs(User::factory()->create());
    $this->getJson('/api/meetings/recent')->assertOk()->assertJsonCount(0, 'data');
});

it('makes a link for later that works for days, and does not count until someone joins', function () {
    Sanctum::actingAs($this->host);
    $code = $this->postJson('/api/meetings/plan', ['title' => 'Catch-up'])->assertCreated()
        ->assertJsonPath('data.kind', 'later')
        ->assertJsonPath('data.youAreIn', false)
        ->json('data.code');

    // Days later, still usable; an instant meeting in between is separate.
    $this->travel(3)->days();
    $this->artisan('meetings:close')->assertSuccessful();
    $this->getJson('/api/meetings/upcoming')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', $code);
    $this->postJson('/api/meetings')->assertCreated()->assertJsonPath('data.kind', 'instant');

    Sanctum::actingAs($this->guest);
    $this->postJson("/api/meetings/{$code}/join")->assertOk()->assertJsonPath('data.status', 'live');

    // Unused "for later" links close after 30 days.
    Sanctum::actingAs($this->host);
    $old = $this->postJson('/api/meetings/plan')->assertCreated()->json('data.code');
    $this->travel(Meeting::LATER_DAYS + 1)->days();
    $this->artisan('meetings:close')->assertSuccessful();
    expect(Meeting::where('code', $old)->value('status'))->toBe('ended');
});

it('schedules a meeting for a day and time, and lists it', function () {
    Sanctum::actingAs($this->host);
    $at = now('Africa/Lagos')->addDay()->setTime(14, 30);
    $this->postJson('/api/meetings/plan', ['title' => 'Logo review', 'scheduled_for' => $at->format('Y-m-d\TH:i')])->assertCreated()
        ->assertJsonPath('data.kind', 'scheduled');
    $this->postJson('/api/meetings/plan', ['scheduled_for' => now('Africa/Lagos')->subHour()->format('Y-m-d\TH:i')])->assertStatus(422);

    $this->getJson('/api/meetings/upcoming')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'Logo review');

    // A day after its time, unused, it closes.
    $this->travelTo($at->copy()->addHours(Meeting::SCHEDULED_GRACE_HOURS + 1));
    $this->artisan('meetings:close')->assertSuccessful();
    $this->getJson('/api/meetings/upcoming')->assertJsonCount(0, 'data');
});
