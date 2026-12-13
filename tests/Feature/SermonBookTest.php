<?php

use App\Models\SermonBook;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    $this->owner = User::factory()->create();
    Sanctum::actingAs($this->owner);
});

function mkBook($t, string $title = 'Walking in grace'): array
{
    return $t->postJson('/api/me/books', ['title' => $title, 'author' => 'Pastor A. Bello'])->assertCreated()->json('data');
}

it('starts a book and lists it', function () {
    $book = mkBook($this);
    expect($book['design'])->toBe('classic')->and($book['chapters'])->toBe([])->and($book['paid'])->toBeFalse();

    $list = $this->getJson('/api/me/books')->assertOk();
    expect($list->json('data.0.title'))->toBe('Walking in grace')->and($list->json('meta.limit'))->toBe(30);
});

it('needs a title and stops at the limit', function () {
    $this->postJson('/api/me/books', ['title' => ' '])->assertStatus(422)->assertJsonValidationErrors('title');

    for ($i = 0; $i < SermonBook::MAX_PER_PERSON; $i++) {
        $b = new SermonBook(['title' => "B{$i}"]);
        $b->user_id = $this->owner->id;
        $b->save();
    }
    $this->postJson('/api/me/books', ['title' => 'One more'])->assertStatus(422)->assertJsonValidationErrors('title');
});

it('saves chapters, the page design and the back cover', function () {
    $book = mkBook($this);
    $res = $this->patchJson("/api/me/books/{$book['id']}", [
        'design' => 'study',
        'settings' => ['accent' => '#1f3a4d', 'size' => 2],
        'chapters' => [['id' => 'c1', 'title' => 'Grace first', 'body' => "One two three.\n\nFour five."], ['id' => 'c2', 'title' => 'Then the walk', 'body' => 'Six seven.']],
        'back' => ['blurb' => 'A message on grace.', 'church' => 'Hope Chapel'],
    ])->assertOk();

    expect($res->json('data.design'))->toBe('study')
        ->and($res->json('data.settings.accent'))->toBe('#1f3a4d')
        ->and($res->json('data.settings.font'))->toBe('auto')
        ->and($res->json('data.chapters.1.title'))->toBe('Then the walk')
        ->and($res->json('data.words'))->toBe(7)
        ->and($res->json('data.back.church'))->toBe('Hope Chapel');
});

it('refuses an unknown design, a bad colour and too many chapters', function () {
    $book = mkBook($this);
    $this->patchJson("/api/me/books/{$book['id']}", ['design' => 'neon'])->assertStatus(422)->assertJsonValidationErrors('design');
    $this->patchJson("/api/me/books/{$book['id']}", ['settings' => ['accent' => 'red']])->assertStatus(422)->assertJsonValidationErrors('settings.accent');
    $many = array_map(fn ($i) => ['id' => "c{$i}", 'title' => 'x', 'body' => 'y'], range(1, 61));
    $this->patchJson("/api/me/books/{$book['id']}", ['chapters' => $many])->assertStatus(422)->assertJsonValidationErrors('chapters');
});

it('keeps cover pictures as files, not inside the cover', function () {
    $book = mkBook($this);
    $png = 'data:image/png;base64,'.base64_encode(random_bytes(2000));

    $this->patchJson("/api/me/books/{$book['id']}", ['cover' => ['title' => 'T', 'photo' => ['src' => $png]]])->assertStatus(422)->assertJsonValidationErrors('cover');

    $url = $this->putJson("/api/me/books/{$book['id']}/images/photo", ['data' => $png])->assertOk()->json('data.url');
    expect($url)->toContain("/api/me/books/{$book['id']}/images/photo?v=");
    $this->patchJson("/api/me/books/{$book['id']}", ['cover' => ['title' => 'T', 'photo' => ['src' => $url]]])->assertOk();

    $this->get("/api/me/books/{$book['id']}/images/photo")->assertOk();

    $this->putJson("/api/me/books/{$book['id']}/images/other", ['data' => $png])->assertNotFound();
    $this->putJson("/api/me/books/{$book['id']}/images/bg", ['data' => 'data:text/html;base64,AAAA'])->assertStatus(422);
    $this->putJson("/api/me/books/{$book['id']}/images/bg", ['data' => 'data:image/jpeg;base64,'.base64_encode(random_bytes(3 * 1024 * 1024 + 10))])->assertStatus(422);
});

it('removes a picture the cover stops using', function () {
    $book = mkBook($this);
    $png = 'data:image/png;base64,'.base64_encode(random_bytes(500));
    $url = $this->putJson("/api/me/books/{$book['id']}/images/bg", ['data' => $png])->json('data.url');
    $this->patchJson("/api/me/books/{$book['id']}", ['cover' => ['background' => ['src' => $url]]])->assertOk();
    $this->get("/api/me/books/{$book['id']}/images/bg")->assertOk();

    $this->patchJson("/api/me/books/{$book['id']}", ['cover' => ['title' => 'No picture now']])->assertOk();
    $this->get("/api/me/books/{$book['id']}/images/bg")->assertNotFound();
});

it('keeps one person\'s books from another', function () {
    $book = mkBook($this);
    Sanctum::actingAs(User::factory()->create());

    $this->getJson("/api/me/books/{$book['id']}")->assertNotFound();
    $this->patchJson("/api/me/books/{$book['id']}", ['title' => 'Mine now'])->assertNotFound();
    $this->deleteJson("/api/me/books/{$book['id']}")->assertNotFound();
    $this->get("/api/me/books/{$book['id']}/images/photo")->assertNotFound();
    expect($this->getJson('/api/me/books')->json('data'))->toBe([]);
});

it('deletes a book and its pictures', function () {
    $book = mkBook($this);
    $this->putJson("/api/me/books/{$book['id']}/images/photo", ['data' => 'data:image/jpeg;base64,'.base64_encode('x')])->assertOk();
    $this->deleteJson("/api/me/books/{$book['id']}")->assertOk();

    expect(SermonBook::count())->toBe(0)->and(Storage::disk('local')->allFiles('sermon-books'))->toBe([]);
});
