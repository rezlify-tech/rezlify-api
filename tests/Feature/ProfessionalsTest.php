<?php

use App\Enums\ShopStatus;
use App\Models\Booking;
use App\Models\City;
use App\Models\Shop;
use App\Models\State;
use App\Models\User;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(StateCitySeeder::class);
    Notification::fake();
});

/** An approved professional (or artisan) in a town, with the given trade and ways of working. */
function makePro(string $name, string $trade, array $modes, string $state, string $town, int $stars = 0): Shop
{
    $st = State::where('slug', $state)->firstOrFail();
    $city = City::where('state_id', $st->id)->where('slug', $town)->firstOrFail();

    $shop = new Shop([
        'name' => $name,
        'description' => 'Careful work, clear prices and on time, every time.',
        'kind' => 'artisan',
        'trade' => $trade,
        'extra_trades' => [],
        'service_modes' => $modes,
        'state_id' => $st->id,
        'city_id' => $city->id,
        'address' => '1 Main Road',
    ]);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now(), 'services_status' => 'active', 'stars_count' => $stars])->save();

    return $shop;
}

it('lists professionals as their own side of the catalog', function () {
    $groups = collect($this->getJson('/api/catalog/trades')->assertOk()->json('data'));

    expect($groups->firstWhere('slug', 'beauty')['side'])->toBe('artisan')
        ->and($groups->firstWhere('slug', 'business')['side'])->toBe('professional')
        ->and(collect($groups->firstWhere('slug', 'business')['trades'])->pluck('slug'))->toContain('hr-consultant', 'accountant')
        ->and(collect($groups->firstWhere('slug', 'tech')['trades'])->firstWhere('slug', 'web-developer')['modes'])->toBe(['online'])
        ->and(collect($groups->firstWhere('slug', 'design-creative')['trades'])->pluck('slug'))->toContain('ai-video-creator', 'ai-content-creator')
        ->and($this->getJson('/api/catalog/trades')->json('modes'))->toContain('online');
});

it('shows people who work online to customers anywhere in Nigeria', function () {
    makePro('Lagos Pixels', 'graphic-designer', ['online'], 'lagos', 'ikeja');
    makePro('Akure Prints', 'graphic-designer', ['walk_in'], 'ondo', 'akure');
    makePro('Kano Studio', 'graphic-designer', ['walk_in'], 'kano', 'kano');

    // A customer in Akure: the local designer first, then the online one from Lagos. Kano is too far.
    $res = $this->getJson('/api/artisans?trade=graphic-designer&lat=7.2526&lng=5.1931')->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('meta.trade.side', 'professional')
        ->assertJsonPath('data.0.name', 'Akure Prints')
        ->assertJsonPath('data.0.worksOnline', false)
        ->assertJsonPath('data.1.name', 'Lagos Pixels')
        ->assertJsonPath('data.1.worksOnline', true);

    // Only online: everyone who works online, wherever they are.
    $this->getJson('/api/artisans?trade=graphic-designer&online=1')
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('meta.online', true)
        ->assertJsonPath('data.0.name', 'Lagos Pixels');

    // Picking a state still includes people who work online from elsewhere.
    $this->getJson('/api/artisans?trade=graphic-designer&state=ondo')->assertJsonPath('meta.total', 2);
});

it('puts the most-starred first when we do not know where the customer is', function () {
    makePro('New Desk', 'hr-consultant', ['online'], 'lagos', 'ikeja', stars: 0);
    makePro('Trusted HR', 'hr-consultant', ['online', 'walk_in'], 'ondo', 'akure', stars: 7);

    $this->getJson('/api/artisans?trade=hr-consultant')
        ->assertJsonPath('data.0.name', 'Trusted HR')
        ->assertJsonPath('data.1.name', 'New Desk');
});

it('books a professional online, with no address, and asks the right questions', function () {
    $pro = makePro('Lagos Pixels', 'graphic-designer', ['online'], 'lagos', 'ikeja');
    $customer = User::factory()->create();
    Sanctum::actingAs($customer);

    $form = $this->getJson("/api/shops/{$pro->slug}/booking-form")->assertOk();
    expect(collect($form->json('data.trades.0.form.fields'))->pluck('key')->all())->toBe(['budget']);

    $this->post("/api/shops/{$pro->slug}/bookings", [
        'trade' => 'graphic-designer',
        'mode' => 'online',
        'when' => now('Africa/Lagos')->addDays(7)->format('Y-m-d'),
        'note' => 'A logo and flyer for my new bakery, warm colours, simple and modern.',
        'details' => ['budget' => '₦20,000 – ₦50,000'],
    ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.mode', 'online');

    $booking = Booking::first();
    expect($booking->mode)->toBe('online')->and($booking->address)->toBeNull();

    // In person isn't one of their ways of working.
    $this->post("/api/shops/{$pro->slug}/bookings", [
        'trade' => 'graphic-designer',
        'mode' => 'home',
        'when' => now('Africa/Lagos')->addDays(7)->format('Y-m-d'),
        'note' => 'Come and design it at my house please, thank you.',
        'details' => ['budget' => 'Not sure yet'],
        'address' => '4 Oba Adesida Road',
    ], ['Accept' => 'application/json'])->assertJsonValidationErrors('mode');
});


it('matches people who want AI videos to AI video creators', function () {
    config(['rezlify.ai.gemini_key' => null, 'rezlify.ai.anthropic_key' => null, 'rezlify.ai.openai_key' => null]);

    $this->postJson('/api/artisans/match', ['text' => 'I need an AI video advert with a talking avatar for my shop'])
        ->assertOk()
        ->assertJsonPath('data.trades.0.slug', 'ai-video-creator');
});

it('finds registration agents for SCUML, trademarks and CAC', function () {
    config(['rezlify.ai.gemini_key' => null, 'rezlify.ai.anthropic_key' => null, 'rezlify.ai.openai_key' => null]);

    $this->postJson('/api/artisans/match', ['text' => 'I need a SCUML certificate for my business'])->assertJsonPath('data.trades.0.slug', 'scuml-agent');
    $this->postJson('/api/artisans/match', ['text' => 'I want to register my logo as a trademark'])->assertJsonPath('data.trades.0.slug', 'trademark-agent');
    $this->postJson('/api/artisans/match', ['text' => 'Help me register my business with CAC'])->assertJsonPath('data.trades.0.slug', 'cac-agent');
});
