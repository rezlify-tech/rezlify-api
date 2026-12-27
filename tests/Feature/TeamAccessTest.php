<?php

use App\Models\EventPage;
use App\Models\TeamMember;
use App\Models\User;
use App\Notifications\RezlifyEmail;
use App\Support\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

/** A signed-in request the way a browser makes it, with a real token. */
function tmAs(User $user, ?User $team = null): array
{
    app('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken] + ($team ? ['X-Team' => $team->id] : []);
}

function tmJoin(User $owner, User $member, string $role): TeamMember
{
    return TeamMember::create(['owner_id' => $owner->id, 'email' => strtolower($member->email), 'user_id' => $member->id, 'role' => $role, 'accepted_at' => now()]);
}

function tmEvent(User $owner): EventPage
{
    $event = new EventPage(['kind' => 'event', 'title' => 'Team Night', 'starts_at' => now()->addWeek()]);
    $event->user_id = $owner->id;
    $event->slug = 'team-night-'.substr(md5(uniqid()), 0, 6);
    $event->status = 'published';
    $event->door_token = str_repeat('d', 40);
    $event->save();

    return $event;
}

beforeEach(function () {
    $this->owner = User::factory()->create(['name' => 'Ada Bello']);
    $this->other = User::factory()->create(['email' => 'helper@example.com']);
});

it('invites by email, and joining needs that email to be confirmed', function () {
    Notification::fake();
    $this->postJson('/api/me/team', ['email' => 'Helper@Example.com', 'role' => 'editor'], tmAs($this->owner))->assertCreated();
    Notification::assertSentOnDemand(RezlifyEmail::class);

    $this->other->forceFill(['email_verified_at' => null])->save();
    expect($this->getJson('/api/me/team', tmAs($this->other))->json('data.invites'))->toBe([]);
    $id = TeamMember::first()->id;
    $this->postJson("/api/me/team/invites/{$id}/accept", [], tmAs($this->other))->assertStatus(422);

    $stranger = User::factory()->create();
    $this->postJson("/api/me/team/invites/{$id}/accept", [], tmAs($stranger))->assertNotFound();

    $this->other->forceFill(['email_verified_at' => now()])->save();
    expect($this->getJson('/api/me/team', tmAs($this->other))->json('data.invites.0.owner_name'))->toBe('Ada Bello');
    $this->postJson("/api/me/team/invites/{$id}/accept", [], tmAs($this->other))->assertOk();
    expect(TeamMember::first()->user_id)->toBe($this->other->id);
});

it('refuses a second invite, a self invite and a made-up role', function () {
    Notification::fake();
    $head = tmAs($this->owner);
    $this->postJson('/api/me/team', ['email' => 'a@example.com', 'role' => 'manager'], $head)->assertCreated();
    $this->postJson('/api/me/team', ['email' => 'a@example.com', 'role' => 'manager'], $head)->assertStatus(422);
    $this->postJson('/api/me/team', ['email' => $this->owner->email, 'role' => 'manager'], $head)->assertStatus(422);
    $this->postJson('/api/me/team', ['email' => 'b@example.com', 'role' => 'owner'], $head)->assertStatus(422);
});

it('lets a manager run events without touching money or deleting', function () {
    tmJoin($this->owner, $this->other, 'manager');
    $event = tmEvent($this->owner);
    $as = fn () => tmAs($this->other, $this->owner);

    expect($this->getJson('/api/me/events', $as())->assertOk()->json('data.0.id'))->toBe($event->id);
    $this->getJson("/api/me/events/{$event->id}/registrations", $as())->assertOk();
    $this->patchJson("/api/me/events/{$event->id}", ['title' => 'Team Night 2'], $as())->assertOk();
    expect($event->fresh()->title)->toBe('Team Night 2')->and($event->fresh()->user_id)->toBe($this->owner->id);

    $this->deleteJson("/api/me/events/{$event->id}", [], $as())->assertForbidden();
    $this->postJson("/api/me/events/{$event->id}/refunds/all", [], $as())->assertForbidden();
    $this->postJson("/api/me/events/{$event->id}/refunds/1/approve", [], $as())->assertForbidden();
    $this->postJson("/api/me/events/{$event->id}/remove-mark", [], $as())->assertForbidden();
    $this->getJson('/api/me/money', $as())->assertForbidden();
    $this->getJson('/api/me/site/earnings', $as())->assertForbidden();
    $this->putJson('/api/me/site/card-fee', [], $as())->assertForbidden();
    $this->postJson('/api/me/site/publish-payments', [], $as())->assertForbidden();
    $this->postJson('/api/me/ai-top-ups', [], $as())->assertForbidden();
});

it('keeps guests, the door and orders from an editor', function () {
    tmJoin($this->owner, $this->other, 'editor');
    $event = tmEvent($this->owner);
    $as = fn () => tmAs($this->other, $this->owner);

    $shown = $this->getJson("/api/me/events/{$event->id}", $as())->assertOk()->json('data');
    expect($shown['door_token'])->toBeNull()->and($shown['money']['earned'])->toBe(0);
    $this->patchJson("/api/me/events/{$event->id}", ['title' => 'New name'], $as())->assertOk();

    foreach (['registrations', 'registrations.csv', 'flyer-guests', 'refunds'] as $private) {
        $this->getJson("/api/me/events/{$event->id}/{$private}", $as())->assertForbidden();
    }
    $this->postJson("/api/me/events/{$event->id}/checkin", ['code' => 'ABCDE12345'], $as())->assertForbidden();
    $this->postJson("/api/me/events/{$event->id}/door", [], $as())->assertForbidden();
    $this->getJson('/api/me/site/orders', $as())->assertForbidden();
    $this->getJson('/api/me/site/enquiries', $as())->assertForbidden();
});

it('lets an editor build a website that belongs to the owner', function () {
    tmJoin($this->owner, $this->other, 'editor');
    $this->postJson('/api/me/site', ['template_key' => 'cornerstone', 'title' => 'Grace Chapel'], tmAs($this->other, $this->owner))->assertCreated();

    expect(\App\Models\Site::sole()->user_id)->toBe($this->owner->id);
    expect($this->getJson('/api/me/sites', tmAs($this->other, $this->owner))->json('data.sites.0.title'))->toBe('Grace Chapel');
    // Without the header the member sees only their own.
    expect($this->getJson('/api/me/sites', tmAs($this->other))->json('data.sites'))->toBe([]);
    $this->deleteJson('/api/me/sites/'.\App\Models\Site::sole()->id, [], tmAs($this->other, $this->owner))->assertForbidden();
});

it('gives door staff the door links and nothing else', function () {
    tmJoin($this->owner, $this->other, 'door');
    $event = tmEvent($this->owner);

    expect($this->getJson('/api/me/team/doors', tmAs($this->other))->assertOk()->json('data.0.door_token'))->toBe(str_repeat('d', 40));
    $this->getJson('/api/me/events', tmAs($this->other, $this->owner))->assertForbidden();
    $this->getJson("/api/me/events/{$event->id}/registrations", tmAs($this->other, $this->owner))->assertForbidden();
});

it('stops at once when someone is removed, and never trusts the header alone', function () {
    $row = tmJoin($this->owner, $this->other, 'manager');
    tmEvent($this->owner);
    $this->getJson('/api/me/events', tmAs($this->other, $this->owner))->assertOk();

    $this->deleteJson("/api/me/team/{$row->id}", [], tmAs($this->owner))->assertOk();
    $this->getJson('/api/me/events', tmAs($this->other, $this->owner))->assertForbidden()->assertJsonPath('code', 'team_gone');

    $stranger = User::factory()->create();
    $this->getJson('/api/me/events', tmAs($stranger, $this->owner))->assertForbidden();
    // Pages that are about the person themselves ignore it.
    $this->getJson('/api/auth/me', tmAs($stranger, $this->owner))->assertOk()->assertJsonPath('data.id', $stranger->id);
});

it('only lists routes that exist', function () {
    $routes = collect(app('router')->getRoutes())->map(fn ($r) => $r->uri())->filter(fn ($uri) => Team::isBusiness($uri))->values();
    $lists = (new ReflectionClass(Team::class));
    foreach ([...$lists->getConstant('EDITOR'), ...$lists->getConstant('MANAGER')] as $rule) {
        [, $path] = explode(' ', $rule, 2);
        $base = rtrim($path, '*');
        expect($routes->contains(fn ($uri) => str_ends_with($path, '*') ? $uri === $base || str_starts_with($uri, $base.'/') : $uri === $path))->toBeTrue($rule);
    }
});

it('asks for an emailed code once that is turned on', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'safe@example.com', 'password' => 'secret-pass-1']);
    $code = function () use ($user) {
        $sent = Notification::sent($user, RezlifyEmail::class)->last();
        preg_match('/\d{6}/', $sent->subject, $m);

        return $m[0];
    };

    $started = $this->postJson('/api/me/two-step/code', [], tmAs($user))->assertOk()->json();
    $this->putJson('/api/me/two-step', ['on' => true, 'challenge' => $started['challenge'], 'code' => $code()], tmAs($user))->assertOk();
    expect($user->fresh()->two_step)->toBeTruthy();

    app('auth')->forgetGuards();
    $first = $this->postJson('/api/auth/login', ['email' => 'safe@example.com', 'password' => 'secret-pass-1'])->assertOk()->json();
    expect($first['two_step'])->toBeTrue()->and($first)->not->toHaveKey('token')->and($first['email'])->toBe('s***e@example.com');

    $this->postJson('/api/auth/two-step', ['challenge' => $first['challenge'], 'code' => $code() === '000000' ? '111111' : '000000'])->assertStatus(422);
    $this->postJson('/api/auth/two-step', ['challenge' => $first['challenge'], 'code' => $code()])->assertOk()->assertJsonStructure(['token', 'user']);
    // The same code does not work twice.
    $this->postJson('/api/auth/two-step', ['challenge' => $first['challenge'], 'code' => $code()])->assertStatus(422);
});

it('locks a sign-in code after five wrong tries', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'lock@example.com', 'password' => 'secret-pass-1']);
    $user->forceFill(['two_step' => true])->save();
    $first = $this->postJson('/api/auth/login', ['email' => 'lock@example.com', 'password' => 'secret-pass-1'])->json();
    preg_match('/\d{6}/', Notification::sent($user, RezlifyEmail::class)->last()->subject, $m);
    $wrong = $m[0] === '000000' ? '111111' : '000000';

    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/auth/two-step', ['challenge' => $first['challenge'], 'code' => $wrong])->assertStatus(422);
    }
    $this->postJson('/api/auth/two-step', ['challenge' => $first['challenge'], 'code' => $m[0]])->assertStatus(422);
});
