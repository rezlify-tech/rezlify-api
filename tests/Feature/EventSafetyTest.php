<?php

use App\Enums\UserStatus;
use App\Http\Controllers\Api\Admin\EventReviewController;
use App\Models\EventOrder;
use App\Models\ModerationLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function sfEvent(array $more = []): array
{
    Mail::fake();
    $user = User::factory()->create(['email_verified_at' => now()]);
    Sanctum::actingAs($user);
    $event = test()->postJson('/api/me/events', array_merge([
        'title' => 'Money Day', 'status' => 'open', 'starts_at' => now()->addWeek()->toIso8601String(),
        'tickets' => [['name' => 'Regular', 'price_naira' => 0]],
    ], $more))->assertCreated()->json('data');

    return [$user, $event];
}

function sfAdmin(array $body = []): Request
{
    $admin = User::factory()->create(['role' => 'admin']);
    $request = Request::create('/api/admin/events', 'POST', $body);
    $request->setUserResolver(fn () => $admin);

    return $request;
}

it('takes a stopped event offline and can bring it back', function () {
    [, $event] = sfEvent();
    $link = "/api/events/{$event['slug']}";
    $this->getJson($link)->assertOk();

    $row = (new EventReviewController)->stop(sfAdmin(['note' => 'Looks like a scam']), $event['id'])->getData(true)['data'];

    expect($row['stopped_by'])->toBe('team')->and($row['reason'])->toBe('Looks like a scam')
        ->and(ModerationLog::query()->where('subject_type', 'event')->count())->toBe(1);
    $this->getJson($link)->assertNotFound();
    $this->getJson('/api/signup-cards?slugs='.$event['slug'])->assertOk()->assertJsonCount(0, 'data');

    (new EventReviewController)->restore(sfAdmin(), $event['id']);
    $this->getJson($link)->assertOk();
});

it('stops the events of a suspended account too', function () {
    [$user, $event] = sfEvent();
    $user->forceFill(['status' => UserStatus::Suspended])->save();

    $this->getJson("/api/events/{$event['slug']}")->assertNotFound();
    $this->getJson('/api/signup-cards?slugs='.$event['slug'])->assertOk()->assertJsonCount(0, 'data');
});

it('does not sell tickets for a day that has passed', function () {
    config(['services.paystack.secret_key' => 'sk_test_x']);
    Http::preventStrayRequests();
    Sanctum::actingAs(User::factory()->create(['email_verified_at' => now()]));
    $paid = [['name' => 'VIP', 'price_naira' => 5000]];
    $this->postJson('/api/me/events', ['title' => 'Old Night', 'status' => 'open', 'starts_at' => now()->subDays(3)->toIso8601String(), 'tickets' => $paid])
        ->assertStatus(422)->assertJsonValidationErrors('starts_at');

    [, $event] = sfEvent(['tickets' => $paid]);
    $this->travel(10)->days();

    $this->postJson("/api/events/{$event['slug']}/register", ['ticket_id' => $event['tickets'][0]['id'], 'name' => 'Ada Bello', 'email' => 'ada@example.com'])
        ->assertStatus(422)->assertJsonPath('message', 'Registration has ended.');
    expect(EventOrder::count())->toBe(0);
});

it('keeps the admin list behind a staff sign-in', function () {
    $this->getJson('/api/admin/events')->assertUnauthorized();
});
