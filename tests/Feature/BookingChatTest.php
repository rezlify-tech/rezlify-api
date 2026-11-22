<?php

use App\Enums\ShopStatus;
use App\Models\Booking;
use App\Models\City;
use App\Models\Conversation;
use App\Models\Meeting;
use App\Models\Message;
use App\Models\PayoutAccount;
use App\Models\Shop;
use App\Models\State;
use App\Models\User;
use App\Notifications\RezlifyEmail;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** An approved designer who works online and can be paid. */
function chatDesigner(): Shop
{
    $lagos = State::where('slug', 'lagos')->first() ?? State::first();
    $owner = User::factory()->create(['name' => 'Ada Okafor']);
    $owner->forceFill(['verified_at' => now()])->save();
    $account = new PayoutAccount([
        'bank_code' => '090110',
        'bank_name' => 'VFD Microfinance Bank',
        'account_number' => '1012345670',
        'account_name' => 'ADA OKAFOR',
        'is_default' => true,
    ]);
    $account->user_id = $owner->id;
    $account->forceFill(['verified_at' => now()])->save();

    $shop = new Shop([
        'name' => 'Ada Designs',
        'description' => 'Logos, flyers and brand kits for small businesses.',
        'kind' => 'professional',
        'trade' => 'graphic-designer',
        'service_modes' => ['online'],
        'state_id' => $lagos->id,
        'city_id' => City::where('state_id', $lagos->id)->value('id'),
        'address' => '12 Allen Avenue, Ikeja',
    ]);
    $shop->user_id = $owner->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now(), 'services_status' => 'active'])->save();

    return $shop;
}

/** The customer sends a request; returns its id. */
function chatRequest(): string
{
    Sanctum::actingAs(test()->customer);

    return test()->post('/api/shops/'.test()->shop->slug.'/bookings', [
        'trade' => 'graphic-designer',
        'mode' => 'online',
        'when' => now('Africa/Lagos')->addDays(14)->format('Y-m-d'),
        'note' => 'Branding for my bakery in Akure: logo, colours and a flyer.',
        'details' => ['budget' => 'Under ₦20,000'],
    ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
}

function chatTerms(): array
{
    return [
        'scope' => 'A logo and one A5 flyer for the bakery, in warm colours.',
        'deliverables' => ['Logo in PNG and SVG', 'A5 flyer, print-ready PDF'],
        'due_on' => now('Africa/Lagos')->addDays(10)->format('Y-m-d'),
        'revisions' => 2,
    ];
}

function chatEmails(User $user, string $kind)
{
    return Notification::sent($user, RezlifyEmail::class)->filter(fn ($n) => $n->kind === $kind);
}

beforeEach(function () {
    config(['rezlify.payments.provider' => 'fake', 'rezlify.payments.fake_transfers_fail' => false]);
    $this->seed(StateCitySeeder::class);
    Notification::fake();
    Event::fake([\App\Events\MessageSent::class, \App\Events\MeetingStarted::class, \App\Events\MeetingEnded::class]);
    Storage::fake('public');
    config(['rezlify.listings.disk' => 'public']);

    $this->shop = chatDesigner();
    $this->designer = $this->shop->user->fresh();
    $this->customer = User::factory()->create(['name' => 'Bisi Bello'])->fresh();
});

it('lets the designer open a chat on a new request, which answers it', function () {
    $id = chatRequest();
    $this->getJson("/api/bookings/{$id}")->assertJsonPath('data.can.discuss', true)->assertJsonPath('data.conversationId', null);

    Sanctum::actingAs($this->designer);
    $res = $this->postJson("/api/bookings/{$id}/discuss")->assertOk()
        ->assertJsonPath('data.status', Booking::ACCEPTED)
        ->assertJsonPath('data.can.invoice', true);
    $chatId = $res->json('conversationId');

    $chat = Conversation::find($chatId);
    expect($chat->booking_id)->toBe($id)
        ->and($chat->buyer_id)->toBe($this->customer->id)
        ->and($chat->seller_id)->toBe($this->designer->id)
        ->and($chat->messages()->first()->body)->toContain('RZK-');
    expect(chatEmails($this->customer, 'booking_discussing'))->toHaveCount(1);

    // Opening it again returns the same chat and doesn't email again.
    $this->postJson("/api/bookings/{$id}/discuss")->assertOk()->assertJsonPath('conversationId', $chatId);
    expect(chatEmails($this->customer, 'booking_discussing'))->toHaveCount(1);

    // The chat says what it's about.
    $this->getJson("/api/conversations/{$chatId}")->assertOk()
        ->assertJsonPath('conversation.about', 'booking')
        ->assertJsonPath('conversation.booking.reference', Booking::find($id)->reference)
        ->assertJsonPath('conversation.booking.viewer', 'artisan');
});

it('lets the customer open the chat without answering the request for the designer', function () {
    $id = chatRequest();

    $chatId = $this->postJson("/api/bookings/{$id}/discuss")->assertOk()
        ->assertJsonPath('data.status', Booking::REQUESTED)
        ->json('conversationId');
    $this->postJson("/api/conversations/{$chatId}/messages", ['body' => 'Hi, can you do it for 20k?'])->assertCreated();
    expect(Booking::find($id)->status)->toBe(Booking::REQUESTED);

    // The designer replying answers it.
    Sanctum::actingAs($this->designer);
    $this->postJson("/api/conversations/{$chatId}/messages", ['body' => 'Yes, let\'s talk about what you need.'])->assertCreated();
    expect(Booking::find($id)->status)->toBe(Booking::ACCEPTED)
        ->and(Booking::find($id)->responded_at)->not->toBeNull();
});

it('lets the designer quote a new request straight away, and puts the quote in the chat', function () {
    $id = chatRequest();

    Sanctum::actingAs($this->designer);
    $this->postJson("/api/bookings/{$id}/invoice", [
        'items' => [['label' => 'Logo and flyer', 'amount' => 18000]],
        'terms' => chatTerms(),
    ])->assertOk()->assertJsonPath('data.status', Booking::QUOTED);

    $chat = Conversation::where('booking_id', $id)->firstOrFail();
    $card = $chat->messages()->where('type', 'quote')->firstOrFail();
    expect($card->sender_id)->toBe($this->designer->id)
        ->and($card->body)->toBe('Quote: ₦18,000')
        ->and($card->meta['bookingId'])->toBe($id);

    // The customer sees it as a card and pays; a note follows in the chat.
    Sanctum::actingAs($this->customer);
    $this->getJson("/api/conversations/{$chat->id}")->assertOk()
        ->assertJsonPath('messages.0.type', 'quote')
        ->assertJsonPath('messages.0.quote.total', 18000)
        ->assertJsonPath('conversation.booking.viewer', 'customer');
    $this->postJson("/api/bookings/{$id}/pay", ['accept_terms' => true])->assertOk();
    $this->postJson("/api/bookings/{$id}/simulate-payment")->assertOk();

    $note = $chat->messages()->where('type', 'system')->latest('id')->first();
    expect($note->body)->toContain('Paid')->and($note->meta['event'])->toBe('paid');
});

it('puts a meeting started from a booking into its chat', function () {
    $id = chatRequest();
    Sanctum::actingAs($this->designer);
    $chatId = $this->postJson("/api/bookings/{$id}/discuss")->json('conversationId');

    $code = $this->postJson('/api/meetings', ['booking_id' => $id])->assertCreated()->json('data.code');

    $card = Message::where('conversation_id', $chatId)->where('type', 'meeting')->firstOrFail();
    expect($card->meta['code'])->toBe($code)
        ->and($card->meta['url'])->toEndWith("/{$code}")
        ->and($card->body)->toBe('Video meeting · now');
});

it('sends a scheduled meeting link to the other person straight away, in the chat and by email', function () {
    $id = chatRequest();
    Sanctum::actingAs($this->designer);
    $this->postJson("/api/bookings/{$id}/discuss")->assertOk();

    $when = now('Africa/Lagos')->addDays(2)->setTime(15, 0);
    $code = $this->postJson('/api/meetings/plan', ['booking_id' => $id, 'scheduled_for' => $when->format('Y-m-d\TH:i')])
        ->assertCreated()
        ->assertJsonPath('data.kind', Meeting::SCHEDULED)
        ->json('data.code');

    $meeting = Meeting::where('code', $code)->first();
    expect($meeting->booking_id)->toBe($id)->and($meeting->title)->toContain('RZK-');

    $card = Message::where('type', 'meeting')->firstOrFail();
    expect($card->body)->toBe('Video meeting · '.$when->format('D j M, g:ia'));
    expect(chatEmails($this->customer, 'meeting_scheduled'))->toHaveCount(1);
});

it('does not let strangers set up meetings for someone else\'s booking', function () {
    $id = chatRequest();
    Sanctum::actingAs(User::factory()->create());
    $this->postJson('/api/meetings', ['booking_id' => $id])->assertNotFound();
    $this->postJson("/api/bookings/{$id}/discuss")->assertNotFound();
});

it('does not open a chat on a declined request', function () {
    $id = chatRequest();
    Sanctum::actingAs($this->designer);
    $this->postJson("/api/bookings/{$id}/decline", ['reply' => 'Fully booked this month, sorry.'])->assertOk();

    Sanctum::actingAs($this->customer);
    $this->getJson("/api/bookings/{$id}")->assertJsonPath('data.can.discuss', false);
    $this->postJson("/api/bookings/{$id}/discuss")->assertStatus(409);
});

it('lists project chats on their own', function () {
    $id = chatRequest();
    Sanctum::actingAs($this->designer);
    $chatId = $this->postJson("/api/bookings/{$id}/discuss")->json('conversationId');

    $this->getJson('/api/conversations?filter=projects')->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $chatId);
});

it('lists the customer\'s bookings with everything loaded up front', function () {
    // Lazy loading is refused outside production; the list must load what each booking shows.
    \Illuminate\Database\Eloquent\Model::preventLazyLoading();
    $id = chatRequest();
    Sanctum::actingAs($this->designer);
    $this->postJson("/api/bookings/{$id}/discuss")->assertOk();

    Sanctum::actingAs($this->customer);
    $this->getJson('/api/me/bookings')->assertOk()->assertJsonPath('data.0.id', $id);

    Sanctum::actingAs($this->designer);
    $this->getJson('/api/me/business/bookings?status=upcoming')->assertOk()->assertJsonPath('data.0.id', $id);
});
