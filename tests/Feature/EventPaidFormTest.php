<?php

use App\Models\EventOrder;
use App\Models\User;
use App\Services\Payments\EventTicketPayments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('takes payment on a form, from ₦100', function () {
    Mail::fake();
    config(['services.paystack.base_url' => 'https://api.paystack.co', 'services.paystack.secret_key' => 'sk_test_x']);
    Http::fake([
        'https://api.paystack.co/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/x']]),
        'https://api.paystack.co/transaction/verify/*' => Http::response(['status' => true, 'data' => ['status' => 'success', 'amount' => 10_000, 'currency' => 'NGN', 'fees' => 150]]),
    ]);
    Sanctum::actingAs(User::factory()->create(['email_verified_at' => now()]));
    $this->postJson('/api/me/events', ['kind' => 'form', 'title' => 'Too small', 'tickets' => [['name' => 'Dues', 'price_naira' => 99]]])->assertStatus(422);
    $form = $this->postJson('/api/me/events', ['kind' => 'form', 'title' => 'Monthly dues', 'status' => 'open', 'tickets' => [['name' => 'Dues', 'price_naira' => 100]]])
        ->assertCreated()->json('data');

    $pay = ['ticket_id' => $form['tickets'][0]['id'], 'email' => 'ada@example.com'];
    $this->postJson("/api/events/{$form['slug']}/register", $pay)->assertStatus(422);
    $this->postJson("/api/events/{$form['slug']}/register", $pay + ['name' => 'Ada Bello'])->assertCreated()->assertJsonPath('pay_url', 'https://checkout.paystack.com/x');

    app(EventTicketPayments::class)->sync(EventOrder::firstOrFail());
    expect(EventOrder::firstOrFail()->status)->toBe(EventOrder::PAID)
        ->and(EventOrder::firstOrFail()->organiser_amount)->toBe(10_000 - 200 - 150);
});
