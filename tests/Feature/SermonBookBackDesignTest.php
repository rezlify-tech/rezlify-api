<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('keeps the back cover design, quote, ISBN and price, and refuses a design that does not exist', function () {
    Sanctum::actingAs(User::factory()->create());
    $id = $this->postJson('/api/me/books', ['title' => 'Grace'])->assertCreated()->json('data.id');

    expect($this->getJson("/api/me/books/{$id}")->json('data.back.layout'))->toBe('auto');

    $this->patchJson("/api/me/books/{$id}", ['back' => ['blurb' => 'A short one.', 'layout' => 'quote', 'quote' => 'Stayed with me.', 'quoteBy' => 'A reader', 'isbn' => '978-1-23456-789-0', 'price' => '₦3,000']])->assertOk();

    $back = $this->getJson("/api/me/books/{$id}")->json('data.back');
    expect($back['layout'])->toBe('quote')->and($back['isbn'])->toBe('978-1-23456-789-0')->and($back['price'])->toBe('₦3,000')->and($back['quoteBy'])->toBe('A reader');

    $this->patchJson("/api/me/books/{$id}", ['back' => ['layout' => 'sparkly']])->assertStatus(422);
});
