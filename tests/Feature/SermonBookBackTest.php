<?php

use App\Models\SermonBook;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('always gives the back cover all its parts, even when only some were saved', function () {
    Sanctum::actingAs(User::factory()->create());
    $id = $this->postJson('/api/me/books', ['title' => 'Grace'])->assertCreated()->json('data.id');
    $book = SermonBook::findOrFail($id);
    $book->back = ['blurb' => 'A short sermon on grace.'];
    $book->save();

    $back = $this->getJson("/api/me/books/{$id}")->assertOk()->json('data.back');

    expect($back['blurb'])->toBe('A short sermon on grace.')
        ->and($back)->toMatchArray(['bio' => '', 'church' => '', 'link' => '', 'layout' => 'auto', 'quote' => '', 'quoteBy' => '', 'isbn' => '', 'price' => '']);
});
