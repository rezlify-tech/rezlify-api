<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('keeps the back cover colours, text size and heading, and refuses a bad colour', function () {
    Sanctum::actingAs(User::factory()->create());
    $id = $this->postJson('/api/me/books', ['title' => 'Grace'])->assertCreated()->json('data.id');

    $this->patchJson("/api/me/books/{$id}", ['back' => ['blurb' => 'Hi', 'bg' => '#112233', 'ink' => '#ffffff', 'accent' => '#c9a96a', 'light' => '#eeeeee', 'size' => 110, 'aboutLabel' => 'The writer']])->assertOk();

    $back = $this->getJson("/api/me/books/{$id}")->json('data.back');
    expect($back['bg'])->toBe('#112233')->and($back['size'])->toBe(110)->and($back['aboutLabel'])->toBe('The writer');

    $this->patchJson("/api/me/books/{$id}", ['back' => ['bg' => 'red']])->assertStatus(422);
    $this->patchJson("/api/me/books/{$id}", ['back' => ['size' => 300]])->assertStatus(422);

    $this->patchJson("/api/me/books/{$id}", ['back' => ['blurb' => 'Hi', 'bg' => null, 'size' => null]])->assertOk();
    expect($this->getJson("/api/me/books/{$id}")->json('data.back.bg'))->toBeNull();
});
