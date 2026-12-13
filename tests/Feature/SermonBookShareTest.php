<?php

use App\Models\SermonBook;
use App\Models\User;
use App\Support\BookPdf;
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
    BookPdf::$runner = null;
});

afterEach(function () {
    BookPdf::$runner = null;
});

function shBook($t, bool $paid = true): int
{
    $id = $t->postJson('/api/me/books', ['title' => 'Walking in Grace', 'author' => 'Pastor Bello'])->assertCreated()->json('data.id');
    $t->patchJson("/api/me/books/{$id}", ['chapters' => [['id' => 'a', 'title' => 'One', 'body' => 'Grace holds.']]])->assertOk();
    if ($paid) {
        $b = SermonBook::findOrFail($id);
        $b->paid_at = now();
        $b->save();
    }

    return $id;
}

function shOn($t, int $id, array $more = []): string
{
    return $t->putJson("/api/me/books/{$id}/share", ['enabled' => true, ...$more])->assertOk()->json('data.share.token');
}

it('keeps sharing for published books only', function () {
    $id = shBook($this, paid: false);

    $this->putJson("/api/me/books/{$id}/share", ['enabled' => true])->assertStatus(402);
    expect($this->getJson("/api/me/books/{$id}")->json('data.share'))->toBeNull();
});

it('makes a link when sharing is switched on, and the book can be read with it', function () {
    $id = shBook($this);
    $token = shOn($this, $id);

    expect($token)->toMatch('/^[a-z0-9]{10}$/');
    $this->getJson("/api/public/books/{$token}")->assertOk()->assertJsonPath('data.title', 'Walking in Grace')->assertJsonPath('data.has_pin', false);
    $this->getJson("/api/public/books/{$token}/content")->assertOk()->assertJsonPath('data.chapters.0.body', 'Grace holds.')->assertJsonPath('data.author', 'Pastor Bello');
});

it('answers 404 when the link is off, unknown, or the book is not published', function () {
    $id = shBook($this);
    $token = shOn($this, $id);

    $this->putJson("/api/me/books/{$id}/share", ['enabled' => false])->assertOk();
    $this->getJson("/api/public/books/{$token}")->assertNotFound();
    $this->getJson('/api/public/books/abcdefghij')->assertNotFound();

    $this->putJson("/api/me/books/{$id}/share", ['enabled' => true])->assertOk();
    $this->getJson("/api/public/books/{$token}")->assertOk();
    $b = SermonBook::findOrFail($id);
    $b->paid_at = null;
    $b->save();
    $this->getJson("/api/public/books/{$token}")->assertNotFound();
});

it('keeps the book behind a PIN, and stores the PIN hashed', function () {
    $id = shBook($this);
    $token = shOn($this, $id, ['pin' => '4821']);

    expect(SermonBook::findOrFail($id)->share_pin)->not->toBe('4821');
    $meta = $this->getJson("/api/public/books/{$token}")->assertOk();
    expect($meta->json('data.has_pin'))->toBeTrue()->and($meta->json('data'))->not->toHaveKey('chapters');

    $this->getJson("/api/public/books/{$token}/content")->assertStatus(403)->assertJsonPath('pin_required', true);
    $this->getJson("/api/public/books/{$token}/content", ['X-Book-Pin' => '1111'])->assertStatus(403);
    $this->getJson("/api/public/books/{$token}/content", ['X-Book-Pin' => '4821'])->assertOk()->assertJsonPath('data.title', 'Walking in Grace');
});

it('stops answering after too many wrong PINs', function () {
    $id = shBook($this);
    $token = shOn($this, $id, ['pin' => '4821']);

    for ($i = 0; $i < 30; $i++) {
        $this->getJson("/api/public/books/{$token}/content", ['X-Book-Pin' => '0000'])->assertStatus(403);
    }
    $this->getJson("/api/public/books/{$token}/content", ['X-Book-Pin' => '4821'])->assertStatus(429);

    $this->putJson("/api/me/books/{$id}/share", ['pin' => '4821'])->assertOk();
    $this->getJson("/api/public/books/{$token}/content", ['X-Book-Pin' => '4821'])->assertOk();
});

it('removes a PIN, and refuses one that is not 4 digits', function () {
    $id = shBook($this);
    $token = shOn($this, $id, ['pin' => '4821']);

    $this->putJson("/api/me/books/{$id}/share", ['pin' => '12'])->assertStatus(422);
    $this->putJson("/api/me/books/{$id}/share", ['pin' => 'abcd'])->assertStatus(422);
    $this->putJson("/api/me/books/{$id}/share", ['pin' => ''])->assertOk()->assertJsonPath('data.share.has_pin', false);
    $this->getJson("/api/public/books/{$token}/content")->assertOk();
});

it('makes a new link that replaces the old one', function () {
    $id = shBook($this);
    $old = shOn($this, $id);

    $new = $this->putJson("/api/me/books/{$id}/share", ['new_link' => true])->assertOk()->json('data.share.token');

    expect($new)->not->toBe($old);
    $this->getJson("/api/public/books/{$old}")->assertNotFound();
    $this->getJson("/api/public/books/{$new}")->assertOk();
});

it('lets only the owner change sharing', function () {
    $id = shBook($this);
    Sanctum::actingAs(User::factory()->create());

    $this->putJson("/api/me/books/{$id}/share", ['enabled' => true])->assertNotFound();
});

it('serves the cover picture only when there is one', function () {
    $id = shBook($this);
    $token = shOn($this, $id);

    $this->getJson("/api/public/books/{$token}")->assertJsonPath('data.has_cover', false);
    $this->get("/api/public/books/{$token}/cover")->assertNotFound();

    $book = SermonBook::findOrFail($id);
    Storage::disk('local')->put($book->imageDir().'/coverprint.jpg', 'jpegbytes');

    $this->getJson("/api/public/books/{$token}")->assertJsonPath('data.has_cover', true);
    $this->get("/api/public/books/{$token}/cover")->assertOk();
});

it('gives the PDF only when the author allowed it, and after the PIN', function () {
    $id = shBook($this);
    $token = shOn($this, $id, ['pin' => '4821']);
    BookPdf::$runner = function (array $cmd, string $dir) {
        file_put_contents("{$dir}/book.pdf", '%PDF-1.7 fake');

        return [0, ''];
    };

    $this->get("/api/public/books/{$token}/pdf")->assertStatus(403);

    $this->putJson("/api/me/books/{$id}/share", ['allow_pdf' => true])->assertOk()->assertJsonPath('data.share.allow_pdf', true);
    $this->get("/api/public/books/{$token}/pdf")->assertStatus(403);
    $this->get("/api/public/books/{$token}/pdf", ['X-Book-Pin' => '4821'])->assertOk();
});
