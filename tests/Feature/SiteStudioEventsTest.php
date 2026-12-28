<?php

use App\Models\EventPage;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function sseEvent(User $owner, string $title, int $days, array $more = []): EventPage
{
    $event = new EventPage(['kind' => $more['kind'] ?? 'event', 'title' => $title, 'starts_at' => now()->addDays($days)]);
    $event->user_id = $owner->id;
    $event->slug = strtolower(str_replace(' ', '-', $title)).'-'.substr(md5(uniqid()), 0, 5);
    $event->status = $more['status'] ?? 'open';
    $event->save();

    return $event;
}

it('gives a website all its owner\'s upcoming events, soonest first, and nothing else', function () {
    $this->actingAs($owner = User::factory()->create(), 'sanctum');
    $this->postJson('/api/me/site', ['template_key' => 'blank', 'title' => 'My website', 'name' => 'allevents'])->assertCreated();
    $other = User::factory()->create();

    sseEvent($owner, 'Later Night', 20);
    sseEvent($owner, 'Soon Night', 3);
    sseEvent($owner, 'Old Night', -5);
    sseEvent($owner, 'Draft Night', 4, ['status' => 'draft']);
    sseEvent($owner, 'Sign Up', 4, ['kind' => 'form']);
    sseEvent($other, 'Not Mine', 2);

    expect(Site::where('name', 'allevents')->exists())->toBeTrue()
        ->and(collect($this->getJson('/api/signup-cards?site=allevents')->assertOk()->json('data'))->pluck('title')->all())->toBe(['Soon Night', 'Later Night']);
    $this->getJson('/api/signup-cards?site=nobody-here')->assertOk()->assertJsonPath('data', []);
});
