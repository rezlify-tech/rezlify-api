<?php

use App\Models\User;
use App\Support\SiteSectionTypes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('lets a page hold an event section and a form section', function () {
    expect(SiteSectionTypes::TYPES)->toContain('rsvp', 'form');
});

it('sends a website only the chosen events and forms that still take people', function () {
    Sanctum::actingAs(User::factory()->create(['email_verified_at' => now()]));
    $make = fn (array $more) => $this->postJson('/api/me/events', array_merge(['title' => 'Money Day', 'status' => 'open', 'tickets' => [['name' => 'Regular', 'price_naira' => 0]]], $more))->assertCreated()->json('data');

    $soon = $make(['starts_at' => now()->addWeek()->toIso8601String()]);
    $past = $make(['title' => 'Last Year', 'starts_at' => now()->subWeek()->toIso8601String()]);
    $draft = $make(['title' => 'Not Ready', 'status' => 'draft']);
    $form = $make(['title' => 'Waitlist', 'kind' => 'form', 'tickets' => []]);

    $this->getJson('/api/signup-cards?slugs='.implode(',', [$form['slug'], $past['slug'], $draft['slug'], $soon['slug']]))
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.slug', $form['slug'])
        ->assertJsonPath('data.1.slug', $soon['slug']);

    $this->getJson('/api/signup-cards')->assertOk()->assertJsonCount(0, 'data');
});
