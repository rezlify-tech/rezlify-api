<?php

use App\Models\SermonBook;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('tells the app whether the book is being tidied, planned or written, and how many chapters', function () {
    Sanctum::actingAs(User::factory()->create());
    $id = $this->postJson('/api/me/books', ['title' => 'Preparation'])->assertCreated()->json('data.id');

    SermonBook::whereKey($id)->update(['ai_status' => 'working', 'ai_progress' => 20, 'ai_strength' => 'full']);
    $tidy = $this->getJson("/api/me/books/{$id}")->assertOk()->json('data.tidy');
    expect($tidy['mode'])->toBe('tidy')->and($tidy['chapters'])->toBe(0);

    SermonBook::whereKey($id)->update(['ai_strength' => 'bkplan']);
    expect($this->getJson("/api/me/books/{$id}")->json('data.tidy.mode'))->toBe('planning');

    SermonBook::whereKey($id)->update(['ai_strength' => 'bkbf', 'ai_draft' => ['stage' => 'writing', 'outline' => [['title' => 'A'], ['title' => 'B'], ['title' => 'C']]]]);
    $writing = $this->getJson("/api/me/books/{$id}")->json('data.tidy');
    expect($writing['mode'])->toBe('writing')->and($writing['chapters'])->toBe(3);
});
