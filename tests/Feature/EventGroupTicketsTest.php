<?php

use App\Models\EventOrder;
use App\Models\EventRegistration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function grpEvent(array $more = []): array
{
    Mail::fake();
    Sanctum::actingAs(User::factory()->create(['email_verified_at' => now()]));

    return test()->postJson('/api/me/events', array_merge([
        'title' => 'Family Day', 'status' => 'open', 'max_per_booking' => 5, 'starts_at' => now()->addWeek()->toIso8601String(),
        'tickets' => [['name' => 'Regular', 'price_naira' => 0, 'capacity' => 3]],
    ], $more))->assertCreated()->json('data');
}

function grpJoin(array $event, array $others, string $phone = '0803 123 4567')
{
    return test()->postJson("/api/events/{$event['slug']}/register", [
        'ticket_id' => $event['tickets'][0]['id'], 'name' => 'Ada Bello', 'email' => 'ada@example.com', 'phone' => $phone, 'others' => $others,
    ]);
}

it('gives each person their own ticket, and only the booker sees them all', function () {
    $event = grpEvent();

    $mine = grpJoin($event, ['Bola Ade', 'Chidi Obi'])->assertCreated()->assertJsonCount(2, 'data.others')->json('data');
    expect(EventRegistration::count())->toBe(3);

    $theirs = $mine['others'][0]['code'];
    $this->getJson("/api/events/{$event['slug']}/tickets/{$theirs}")->assertOk()
        ->assertJsonPath('data.name', 'Bola Ade')->assertJsonPath('data.others', [])->assertJsonPath('data.group', true);
});

it('refuses more people than there are seats, and keeps one each when asked', function () {
    grpJoin(grpEvent(), ['Bola Ade', 'Chidi Obi', 'Dayo Cole'])->assertStatus(422);
    grpJoin(grpEvent(['one_per_person' => true]), ['Bola Ade'])->assertStatus(422);
    expect(EventRegistration::count())->toBe(0);
});

it('charges for everyone in one payment', function () {
    config(['services.paystack.base_url' => 'https://api.paystack.co', 'services.paystack.secret_key' => 'sk_test_x']);
    Http::fake([
        'https://api.paystack.co/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/x']]),
        'https://api.paystack.co/transaction/verify/*' => Http::response(['status' => true, 'data' => ['status' => 'success', 'amount' => 1_000_000, 'currency' => 'NGN', 'fees' => 25_000]]),
    ]);
    $event = grpEvent(['tickets' => [['name' => 'VIP', 'price_naira' => 5000, 'capacity' => 2]]]);

    $reference = grpJoin($event, ['Bola Ade'])->assertCreated()->json('reference');
    expect(EventOrder::firstOrFail()->amount)->toBe(1_000_000);
    // Both seats are kept while the money is on its way.
    grpJoin($event, [], '0803 123 4568')->assertStatus(422);

    $this->postJson("/api/events/{$event['slug']}/orders/{$reference}/check")->assertOk()
        ->assertJsonPath('status', 'paid')->assertJsonPath('data.paid_naira', 5000)->assertJsonCount(1, 'data.others');
    expect(EventRegistration::count())->toBe(2);
});
