<?php

use App\Models\EventOrder;
use App\Models\EventPage;
use App\Models\IdentityVerification;
use App\Models\PayoutAccount;
use App\Models\Report;
use App\Models\User;
use App\Services\Payments\EventTicketPayments;
use App\Services\Payments\EventTicketPayouts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function rpEvent(array $more = []): array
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

function rpAdmin(): void
{
    Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
}

it('lets a visitor report a page without an account, and counts them once', function () {
    [, $event] = rpEvent();
    $url = "/api/events/{$event['slug']}/report";

    $this->postJson($url, ['reason' => 'other'])->assertStatus(422);
    $this->postJson($url, ['reason' => 'scam', 'details' => 'Asks for money first'])->assertCreated();
    $this->postJson($url, ['reason' => 'offensive'])->assertCreated();

    expect(Report::count())->toBe(1)
        ->and(Report::first()->reporter_id)->toBeNull()
        ->and(Report::first()->details)->toBe('Asks for money first');
});

it('leaves the page and its money alone however many reports come in', function () {
    config(['services.paystack.base_url' => 'https://api.paystack.co', 'services.paystack.secret_key' => 'sk_test_x', 'rezlify.payments.site_payouts' => 'paystack']);
    Http::preventStrayRequests();
    Http::fake([
        'https://api.paystack.co/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/x']]),
        'https://api.paystack.co/transaction/verify/*' => Http::response(['status' => true, 'data' => ['status' => 'success', 'amount' => 500_000, 'currency' => 'NGN', 'fees' => 17_500]]),
        'https://api.paystack.co/transferrecipient' => Http::response(['status' => true, 'data' => ['recipient_code' => 'RCP_test']]),
        'https://api.paystack.co/transfer' => Http::response(['status' => true, 'message' => 'ok', 'data' => ['status' => 'success']]),
    ]);
    [$user, $event] = rpEvent(['tickets' => [['name' => 'VIP', 'price_naira' => 5000]]]);
    $account = new PayoutAccount(['user_id' => $user->id, 'bank_code' => '058', 'bank_name' => 'GTBank', 'account_number' => '0123456789', 'account_name' => 'Organiser', 'is_default' => true]);
    $account->forceFill(['verified_at' => now()])->save();
    (new IdentityVerification)->forceFill(['user_id' => $user->id, 'type' => 'bvn', 'provider' => 'paystack', 'provider_reference' => 'CUS_test', 'id_last4' => '1234', 'id_hash' => 'test', 'name_on_record' => 'Organiser', 'first_name' => 'Organiser', 'last_name' => 'One', 'liveness_score' => 0, 'status' => 'approved'])->save();
    $this->postJson("/api/events/{$event['slug']}/register", ['ticket_id' => $event['tickets'][0]['id'], 'name' => 'Ada Bello', 'email' => 'ada@example.com', 'phone' => '0803 123 4567'])->assertCreated();
    app(EventTicketPayments::class)->sync(EventOrder::firstOrFail());
    $this->travel(9)->days();

    foreach (['one', 'two', 'three'] as $visitor) {
        (new Report)->forceFill(['reportable_type' => 'event', 'reportable_id' => $event['id'], 'reporter_key' => $visitor, 'reason' => 'scam', 'status' => 'open'])->save();
    }
    $this->getJson("/api/events/{$event['slug']}")->assertOk();
    expect(app(EventTicketPayouts::class)->releaseDue())->toBe(1);

    rpAdmin();
    $this->postJson('/api/admin/reports/resolve', ['type' => 'event', 'id' => $event['id'], 'action' => 'dismiss', 'note' => 'Checked, genuine'])->assertOk();
    expect(Report::where('status', 'dismissed')->count())->toBe(3);
});

it('shows a reported page in the reports list, where the team can stop it', function () {
    [, $event] = rpEvent();
    $this->postJson("/api/events/{$event['slug']}/report", ['reason' => 'fake_item'])->assertCreated();

    rpAdmin();
    $this->getJson('/api/admin/reports?type=event')->assertOk()
        ->assertJsonPath('data.0.target.title', 'Money Day')
        ->assertJsonPath('data.0.reports.0.reporter', 'A visitor')
        ->assertJsonPath('data.0.reports.0.reasonLabel', 'Not real, or pretending to be someone else');

    $this->postJson('/api/admin/reports/resolve', ['type' => 'event', 'id' => $event['id'], 'action' => 'stop_event', 'note' => 'No such event'])->assertOk();

    expect(EventPage::findOrFail($event['id'])->suspended_at)->not->toBeNull()
        ->and(Report::first()->status->value)->toBe('actioned');
    $this->getJson("/api/events/{$event['slug']}")->assertNotFound();
});
