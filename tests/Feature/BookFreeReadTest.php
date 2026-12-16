<?php

use App\Models\SermonBook;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    Cache::flush();
    $this->owner = User::factory()->create();
    Sanctum::actingAs($this->owner);
});

function frBook($t): int
{
    $id = $t->postJson('/api/me/books', ['title' => 'Walking in Grace', 'author' => 'Pastor Bello'])->assertCreated()->json('data.id');
    $t->patchJson("/api/me/books/{$id}", ['chapters' => [
        ['id' => 'a', 'title' => 'One', 'body' => 'First chapter text.'],
        ['id' => 'b', 'title' => 'Two', 'body' => 'Second chapter secret.'],
        ['id' => 'c', 'title' => 'Three', 'body' => 'Third chapter secret.'],
    ]])->assertOk();
    $b = SermonBook::findOrFail($id);
    $b->paid_at = now();
    $b->save();

    return $id;
}

function frOn($t, int $id, array $more = []): string
{
    return $t->putJson("/api/me/books/{$id}/share", ['enabled' => true, ...$more])->assertOk()->json('data.share.token');
}

it('sends the whole book when no free chapters are set', function () {
    $id = frBook($this);
    $token = frOn($this, $id);

    $this->getJson("/api/public/books/{$token}/content")->assertOk()
        ->assertJsonCount(3, 'data.chapters')->assertJsonPath('data.locked', false)->assertJsonPath('data.total_chapters', 3);
    $this->getJson("/api/public/books/{$token}")->assertOk()->assertJsonPath('data.free_chapters', null)->assertJsonPath('data.total_chapters', 3);
});

it('sends only the free chapters, and never the text of a locked one', function () {
    $id = frBook($this);
    $token = frOn($this, $id, ['free_chapters' => 1]);

    $res = $this->getJson("/api/public/books/{$token}/content")->assertOk()
        ->assertJsonCount(1, 'data.chapters')->assertJsonPath('data.chapters.0.body', 'First chapter text.')
        ->assertJsonPath('data.locked', true)->assertJsonPath('data.total_chapters', 3);
    expect($res->getContent())->not->toContain('secret');
    $this->getJson("/api/public/books/{$token}")->assertOk()->assertJsonPath('data.free_chapters', 1);
});

it('is not locked when the free chapters cover the whole book', function () {
    $id = frBook($this);
    $token = frOn($this, $id, ['free_chapters' => 5]);

    $this->getJson("/api/public/books/{$token}/content")->assertOk()->assertJsonCount(3, 'data.chapters')->assertJsonPath('data.locked', false);
});

it('turns the PDF off for a sample, and refuses it', function () {
    $id = frBook($this);
    $token = frOn($this, $id, ['allow_pdf' => true, 'free_chapters' => 2]);

    $this->getJson("/api/me/books/{$id}")->assertOk()->assertJsonPath('data.share.allow_pdf', false)->assertJsonPath('data.share.free_chapters', 2);
    $this->get("/api/public/books/{$token}/pdf")->assertStatus(403);
});

it('opens the whole book again when the free chapters are cleared', function () {
    $id = frBook($this);
    $token = frOn($this, $id, ['free_chapters' => 1]);

    $this->putJson("/api/me/books/{$id}/share", ['free_chapters' => null])->assertOk()->assertJsonPath('data.share.free_chapters', null);
    $this->getJson("/api/public/books/{$token}/content")->assertOk()->assertJsonCount(3, 'data.chapters')->assertJsonPath('data.locked', false);
});

it('refuses a free chapter count that makes no sense', function () {
    $id = frBook($this);
    frOn($this, $id);

    $this->putJson("/api/me/books/{$id}/share", ['free_chapters' => -1])->assertStatus(422);
    $this->putJson("/api/me/books/{$id}/share", ['free_chapters' => 'many'])->assertStatus(422);
});

it('lets an author offer nothing free, and turns the PDF off', function () {
    $id = frBook($this);
    frOn($this, $id);

    $this->putJson("/api/me/books/{$id}/share", ['free_chapters' => 0])->assertOk();

    $book = \App\Models\SermonBook::findOrFail($id);
    expect($book->free_chapters)->toBe(0)
        ->and((bool) $book->share_pdf)->toBeFalse();
});
