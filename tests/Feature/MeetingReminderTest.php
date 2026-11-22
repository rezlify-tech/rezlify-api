<?php

use App\Models\Meeting;
use App\Models\User;
use App\Notifications\RezlifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

function reminderMeeting(User $host, \Illuminate\Support\Carbon $at, \Illuminate\Support\Carbon $made): Meeting
{
    $m = new Meeting(['title' => 'Logo review', 'kind' => Meeting::SCHEDULED, 'scheduled_for' => $at, 'max_people' => 4, 'minutes' => 35]);
    $m->host_id = $host->id;
    $m->save();
    $m->forceFill(['created_at' => $made])->save();

    return $m;
}

function reminders(User $user, string $kind)
{
    return Notification::sent($user, RezlifyEmail::class)->filter(fn ($n) => $n->kind === $kind);
}

beforeEach(function () {
    Notification::fake();
    $this->host = User::factory()->create(['name' => 'Ada Okafor']);
});

it('reminds 15 minutes before, once', function () {
    $this->travelTo(now('Africa/Lagos')->setTime(14, 0)->utc());
    reminderMeeting($this->host, now()->addMinutes(14), now()->subDay());

    $this->artisan('meetings:remind')->assertSuccessful();
    $this->artisan('meetings:remind')->assertSuccessful();

    expect(reminders($this->host, 'meeting_reminder_soon'))->toHaveCount(1);
});

it('does not remind for a meeting made just before it starts, or one that ended', function () {
    $this->travelTo(now('Africa/Lagos')->setTime(14, 0)->utc());
    reminderMeeting($this->host, now()->addMinutes(10), now()->subMinutes(2));
    reminderMeeting($this->host, now()->addMinutes(10), now()->subDay())->forceFill(['status' => Meeting::ENDED])->save();

    $this->artisan('meetings:remind')->assertSuccessful();

    expect(reminders($this->host, 'meeting_reminder_soon'))->toHaveCount(0);
});

it('reminds at 8am on the day for meetings made a day or more ahead', function () {
    $this->travelTo(now('Africa/Lagos')->setTime(7, 30)->utc());
    $m = reminderMeeting($this->host, now('Africa/Lagos')->setTime(15, 0)->utc(), now()->subDays(2));

    $this->artisan('meetings:remind');
    expect(reminders($this->host, 'meeting_reminder_day'))->toHaveCount(0);

    $this->travelTo(now('Africa/Lagos')->setTime(8, 1)->utc());
    $this->artisan('meetings:remind');
    $this->artisan('meetings:remind');
    expect(reminders($this->host, 'meeting_reminder_day'))->toHaveCount(1)
        ->and($m->fresh()->day_reminded_at)->not->toBeNull();
});
