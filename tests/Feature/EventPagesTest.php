<?php

use App\Models\EventPage;
use App\Models\EventRegistration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function evtUser(): User
{
    return User::factory()->create(['email_verified_at' => now()]);
}

function evtMake(User $user, array $more = []): array
{
    Sanctum::actingAs($user);

    return test()->postJson('/api/me/events', array_merge([
        'title' => 'Faith and Work',
        'status' => 'open',
        'tickets' => [['name' => 'Regular', 'price_naira' => 0]],
    ], $more))->assertCreated()->json('data');
}

function evtJoin(array $event, array $more = [])
{
    return test()->postJson("/api/events/{$event['slug']}/register", array_merge([
        'ticket_id' => $event['tickets'][0]['id'] ?? null,
        'name' => 'Ada Bello',
        'phone' => '0803 123 4567',
    ], $more));
}

it('lets someone make an event and a visitor register without an account', function () {
    $event = evtMake(evtUser());

    $code = evtJoin($event)->assertCreated()->json('data.code');

    expect($code)->toHaveLength(10);
    $this->getJson("/api/events/{$event['slug']}")->assertOk()->assertJsonPath('data.registered', 1);
    $this->getJson("/api/events/{$event['slug']}/tickets/{$code}")->assertOk()->assertJsonPath('data.name', 'Ada Bello');
});

it('hides drafts and refuses paid tickets for now', function () {
    $user = evtUser();
    $draft = evtMake($user, ['status' => 'draft']);

    $this->getJson("/api/events/{$draft['slug']}")->assertNotFound();
    $this->postJson('/api/me/events', ['title' => 'Paid one', 'tickets' => [['name' => 'VIP', 'price_naira' => 5000]]])
        ->assertStatus(422);
});

it('stops at the number of places and refuses the same person twice', function () {
    $event = evtMake(evtUser(), ['capacity' => 2]);

    evtJoin($event)->assertCreated();
    evtJoin($event)->assertStatus(422);
    evtJoin($event, ['phone' => '0803 123 4568'])->assertCreated();
    evtJoin($event, ['phone' => '0803 123 4569'])->assertStatus(422);

    expect(EventRegistration::query()->count())->toBe(2);
});

it('checks the answers and never asks for secrets', function () {
    $user = evtUser();
    $event = evtMake($user, ['questions' => [['label' => 'Your church', 'type' => 'text', 'required' => true]]]);

    evtJoin($event)->assertStatus(422);
    evtJoin($event, ['answers' => [$event['questions'][0]['id'] => 'Grace Chapel']])->assertCreated();

    Sanctum::actingAs($user);
    $this->postJson('/api/me/events', ['title' => 'Bad form', 'questions' => [['label' => 'Your bank PIN', 'type' => 'text']]])
        ->assertStatus(422);
});

it('collects a plain form without a name or ticket', function () {
    $form = evtMake(evtUser(), ['kind' => 'form', 'tickets' => [], 'questions' => [['label' => 'Feedback', 'type' => 'long', 'required' => true]]]);

    $this->postJson("/api/events/{$form['slug']}/register", ['answers' => [$form['questions'][0]['id'] => 'Great']])->assertCreated();
});

it('checks a ticket in once, exports a safe spreadsheet and keeps others out', function () {
    $owner = evtUser();
    $event = evtMake($owner);
    $code = evtJoin($event, ['name' => '=HYPERLINK(1)'])->json('data.code');

    Sanctum::actingAs($owner);
    $this->postJson("/api/me/events/{$event['id']}/checkin", ['code' => strtolower($code)])->assertOk()->assertJsonPath('first_time', true);
    $this->postJson("/api/me/events/{$event['id']}/checkin", ['code' => $code])->assertOk()->assertJsonPath('first_time', false);
    expect($this->get("/api/me/events/{$event['id']}/registrations.csv")->assertOk()->streamedContent())->toContain("'=HYPERLINK(1)");

    Sanctum::actingAs(evtUser());
    $this->getJson("/api/me/events/{$event['id']}/registrations")->assertNotFound();
});

it('copies an event to host it again, and will not delete one people joined', function () {
    $owner = evtUser();
    $event = evtMake($owner, ['starts_at' => now()->addWeek()->toIso8601String()]);
    evtJoin($event)->assertCreated();

    Sanctum::actingAs($owner);
    $this->deleteJson("/api/me/events/{$event['id']}")->assertStatus(422);
    $copy = $this->postJson("/api/me/events/{$event['id']}/duplicate")->assertCreated()->json('data');

    expect($copy['status'])->toBe('draft')
        ->and($copy['starts_at'])->toBeNull()
        ->and($copy['registered'])->toBe(0)
        ->and($copy['tickets'])->toHaveCount(1)
        ->and(EventPage::query()->count())->toBe(2);
});

it('offers a flyer only when the organiser switches it on, and counts the ones made', function () {
    $owner = evtUser();
    $event = evtMake($owner);

    $this->getJson("/api/events/{$event['slug']}")->assertJsonPath('data.flyer', null);
    $this->postJson("/api/events/{$event['slug']}/flyer-made")->assertNotFound();

    Sanctum::actingAs($owner);
    $this->patchJson("/api/me/events/{$event['id']}", [
        'flyer_on' => true,
        'flyer_config' => [
            'photo' => ['x' => 0.3, 'y' => 0.2, 'w' => 0.4, 'shape' => 'circle'],
            'name' => ['x' => 0.1, 'y' => 0.7, 'w' => 0.8, 'h' => 0.08, 'color' => '#ffffff', 'align' => 'center', 'caps' => false],
        ],
    ])->assertOk()->assertJsonPath('data.flyer.config.photo.shape', 'circle');

    $this->postJson("/api/events/{$event['slug']}/flyer-made")->assertOk();
    expect(EventPage::query()->value('flyers_made'))->toBe(1);
});
