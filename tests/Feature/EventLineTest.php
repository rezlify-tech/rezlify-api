<?php

use App\Models\EventRegistration;
use App\Models\Setting;
use App\Models\User;
use App\Support\Line;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function wlEvent(string $title = 'Big Show'): array
{
    Mail::fake();
    Sanctum::actingAs(User::factory()->create(['email_verified_at' => now()]));

    return test()->postJson('/api/me/events', [
        'title' => $title, 'status' => 'open', 'starts_at' => now()->addWeek()->toIso8601String(),
        'tickets' => [['name' => 'Regular', 'price_naira' => 0]],
    ])->assertCreated()->json('data');
}

function wlBook(array $event, int $n, ?string $turn = null)
{
    return test()->postJson("/api/events/{$event['slug']}/register", [
        'ticket_id' => $event['tickets'][0]['id'], 'name' => "Guest {$n}", 'phone' => '0803 123 45'.str_pad((string) $n, 2, '0', STR_PAD_LEFT), 'turn' => $turn,
    ]);
}

/** Fills the head of the line, so the next person has to wait. */
function wlCrowd(string $slug, int $people): void
{
    foreach (range(1, $people) as $i) {
        Line::take($slug);
    }
}

it('lets people straight in when it is quiet', function () {
    $this->freezeTime();
    $event = wlEvent();

    $this->postJson("/api/events/{$event['slug']}/line")->assertOk()->assertJsonPath('data.wait_seconds', 0);
    wlBook($event, 1)->assertCreated();
});

it('gives waiting people a time, and books them when it comes', function () {
    $this->freezeTime();
    Setting::set('event_line_per_minute', 60);
    $event = wlEvent();
    wlCrowd($event['slug'], 40);

    $turn = $this->postJson("/api/events/{$event['slug']}/line")->assertOk()->assertJsonPath('data.wait_seconds', 10)->json('data.turn');
    wlBook($event, 1, $turn)->assertStatus(429)->assertJsonPath('line.turn', $turn);
    expect(EventRegistration::count())->toBe(0);

    $this->travel(10)->seconds();
    wlBook($event, 1, $turn)->assertCreated();
});

it('puts someone who skipped the page in the line too', function () {
    $this->freezeTime();
    Setting::set('event_line_per_minute', 60);
    $event = wlEvent();
    wlCrowd($event['slug'], 40);

    wlBook($event, 1)->assertStatus(429)->assertJsonPath('line.per_minute', 60);
    wlBook($event, 1, 'made.up.turn')->assertStatus(429);
    expect(EventRegistration::count())->toBe(0);
});

it('does not take a turn made for another event, or an old one', function () {
    $this->freezeTime();
    Setting::set('event_line_per_minute', 60);
    $event = wlEvent();
    wlCrowd($event['slug'], 40);

    wlBook($event, 1, Line::turn('another-event'))->assertStatus(429);
    wlBook($event, 1, Line::turn($event['slug'], (int) now()->subHour()->getPreciseTimestamp(3)))->assertStatus(429);
});

it('can be turned off', function () {
    Setting::set('event_line_per_minute', 0);
    $event = wlEvent();
    wlCrowd($event['slug'], 40);

    wlBook($event, 1)->assertCreated();
});

it('will not load test a real event', function () {
    $event = wlEvent('Wedding of the year');

    $this->artisan('rezlify:load-test', ['slug' => $event['slug']])->expectsOutputToContain('Load test')->assertFailed();
});

it('measures a test event and clears up after itself', function () {
    $event = wlEvent('Load test');
    $this->patchJson("/api/me/events/{$event['id']}", ['send_email' => false])->assertOk();
    config(['services.proxy.key' => 'test-key']);
    Http::fake(function () {
        usleep(20_000);

        return Http::response([], 201);
    });

    $this->artisan('rezlify:load-test', ['slug' => $event['slug'], '--seconds' => 1, '--url' => 'https://api.test/api'])
        ->expectsOutputToContain('Best healthy rate')->expectsOutputToContain('Removed 0 test bookings')->assertSuccessful();

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/register') && str_starts_with($request['name'], 'Load test ') && $request['turn'] !== '' && $request->hasHeader('X-Proxy-Key', 'test-key'));
});
