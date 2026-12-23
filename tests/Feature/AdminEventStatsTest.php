<?php

use App\Http\Controllers\Api\Admin\StatsController;
use App\Models\EventOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('counts events, forms and ticket money on the admin home', function () {
    Sanctum::actingAs(User::factory()->create(['email_verified_at' => now()]));
    $event = $this->postJson('/api/me/events', ['title' => 'Worship Night', 'tickets' => [['name' => 'VIP', 'price_naira' => 5000]]])->assertCreated()->json('data');
    $this->postJson('/api/me/events', ['kind' => 'form', 'title' => 'Survey'])->assertCreated();
    EventOrder::create([
        'event_page_id' => $event['id'], 'event_ticket_type_id' => $event['tickets'][0]['id'], 'name' => 'Ada Bello', 'email' => 'ada@example.com',
        'reference' => 'EV-ABCDEF123456', 'amount' => 500_000, 'rezlify_fee' => 10_000, 'organiser_amount' => 472_500,
        'status' => EventOrder::PAID, 'paid_at' => now(),
    ]);

    $staff = Mockery::mock(User::class)->makePartial();
    $staff->shouldReceive('hasPermission')->andReturn(true);
    $request = Request::create('/api/admin/stats', 'GET', ['period' => 'month']);
    $request->setUserResolver(fn () => $staff);
    $data = (new StatsController)($request)->getData(true)['data'];
    $metric = collect($data['metrics'])->keyBy('key');
    $now = collect($data['now'])->keyBy('key');

    expect($metric['newEvents']['value'])->toBe(1)
        ->and($metric['newForms']['value'])->toBe(1)
        ->and($metric['eventSales']['value'])->toBe(5000)
        ->and($metric['eventFees']['value'])->toBe(100)
        ->and($metric['earned']['value'])->toBe(100)
        ->and($now['eventsHeld']['value'])->toBe(4725)
        ->and($now['earnedAll']['value'])->toBe(100);
});
