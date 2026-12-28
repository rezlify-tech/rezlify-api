<?php

use App\Models\EventPage;
use App\Models\EventPayout;
use App\Models\User;
use App\Notifications\RezlifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['rezlify.admin_emails' => ['boss@example.com']]);
    Notification::fake();

    $this->owner = User::factory()->create(['name' => 'Ada Obi']);
    $this->event = new EventPage(['kind' => 'event', 'title' => 'Money Night', 'starts_at' => now()->addDays(10)]);
    $this->event->user_id = $this->owner->id;
    $this->event->slug = 'money-night';
    $this->event->status = 'open';
    $this->event->save();
});

function maPayout(string $status, ?string $reason, int $minutesAgo): void
{
    $payout = EventPayout::create(['event_page_id' => test()->event->id, 'user_id' => test()->owner->id, 'amount' => 250_000, 'status' => $status, 'failure_reason' => $reason]);
    $payout->forceFill(['created_at' => now()->subMinutes($minutesAgo), 'updated_at' => now()->subMinutes($minutesAgo)])->saveQuietly(['timestamps' => false]);
}

it('emails staff once about a payout that keeps failing', function () {
    maPayout('failed', 'No bank account on file', 45);

    $this->artisan('money:alert')->assertSuccessful();
    $this->artisan('money:alert')->assertSuccessful();

    Notification::assertSentOnDemandTimes(RezlifyEmail::class, 1);
    Notification::assertSentOnDemand(RezlifyEmail::class, fn ($n) => $n->kind === 'money_stuck_admin');
});

it('gives the retries half an hour, and reports transfers stuck for a day', function () {
    maPayout('failed', 'Payment provider unavailable', 5);
    maPayout('processing', null, 60);
    $this->artisan('money:alert')->assertSuccessful();
    Notification::assertNothingSent();

    $this->travel(25)->hours();
    $this->artisan('money:alert')->expectsOutput('Emailed staff about 2 payout(s).')->assertSuccessful();

    Notification::assertSentOnDemandTimes(RezlifyEmail::class, 1);
});

it('stays quiet about money that is simply waiting to be sent', function () {
    maPayout('failed', 'Waiting to be sent', 90);

    $this->artisan('money:alert')->assertSuccessful();

    Notification::assertNothingSent();
});
