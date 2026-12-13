<?php

use App\Models\SermonBook;
use App\Models\User;
use App\Support\BookPdf;
use App\Support\BookTypst;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    $this->owner = User::factory()->create();
    Sanctum::actingAs($this->owner);
    BookPdf::$runner = null;
});

afterEach(function () {
    BookPdf::$runner = null;
});

function pdfBook($t, bool $paid = false): SermonBook
{
    $id = $t->postJson('/api/me/books', ['title' => 'Walking in Grace', 'author' => 'Pastor A. Bello'])->assertCreated()->json('data.id');
    $t->patchJson("/api/me/books/{$id}", ['chapters' => [
        ['id' => 'a', 'title' => 'Grace first', 'body' => "He said \"hi\" and #more \\ here.\n\nSecond paragraph."],
        ['id' => 'b', 'title' => 'Empty', 'body' => ''],
    ]])->assertOk();
    $book = SermonBook::findOrFail($id);
    if ($paid) {
        $book->paid_at = now();
        $book->save();
    }

    return $book;
}

it('writes text as Typst strings so nothing can be read as markup', function () {
    expect(BookTypst::str('He said "hi" \\ #x $y'))->toBe('"He said \\"hi\\" \\\\ #x $y"')
        ->and(BookTypst::str("line\nbreak"))->toBe('"line\\nbreak"')
        ->and(BookTypst::str(null))->toBe('""');
});

it('lays a book out in each design and leaves out empty chapters', function () {
    $book = ['title' => 'T', 'subtitle' => null, 'author' => 'A', 'design' => 'classic', 'settings' => ['accent' => '#1f3a4d', 'font' => 'auto', 'size' => 2], 'chapters' => [
        ['title' => 'One', 'body' => 'First.'], ['title' => 'Blank', 'body' => ' '], ['title' => '', 'body' => 'Third.'],
    ]];
    foreach (['classic', 'modern', 'study', 'devotional', 'bold', 'booklet'] as $d) {
        $src = BookTypst::source([...$book, 'design' => $d], 'cover.jpg', 'back.png');
        expect(substr_count($src, '#heading(level: 1)'))->toBe(2)
            ->and($src)->toContain('image("cover.jpg"')->toContain('image("back.png"')->toContain('#1f3a4d')->toContain('"Chapter 2"');
    }
    expect(BookTypst::source([...$book, 'design' => 'nonsense'], null, null))->toContain('CHAPTER')->not->toContain('image(');
    expect(BookTypst::source([...$book, 'settings' => ['accent' => 'red;evil']], null, null))->toContain('#2f6f8f')->not->toContain('evil');
});

it('keeps the PDF for people who have not published', function () {
    $book = pdfBook($this);

    $this->getJson("/api/me/books/{$book->id}/pdf")->assertStatus(402)->assertJsonPath('message', 'Publish this book to download its PDF.');
});

it('makes the PDF for a published book and reuses it until the book changes', function () {
    $book = pdfBook($this, paid: true);
    $runs = 0;
    BookPdf::$runner = function (array $cmd, string $dir) use (&$runs) {
        $runs++;
        expect($cmd[1])->toBe('compile')->and(file_get_contents("{$dir}/book.typ"))->toContain('Grace first');
        file_put_contents("{$dir}/book.pdf", '%PDF-1.7 fake');

        return [0, ''];
    };

    $res = $this->get("/api/me/books/{$book->id}/pdf")->assertOk();
    expect($res->headers->get('content-type'))->toContain('application/pdf')->and($runs)->toBe(1);

    $this->get("/api/me/books/{$book->id}/pdf")->assertOk();
    expect($runs)->toBe(1);

    $this->travel(5)->seconds();
    $this->patchJson("/api/me/books/{$book->id}", ['title' => 'Changed'])->assertOk();
    $this->get("/api/me/books/{$book->id}/pdf")->assertOk();
    expect($runs)->toBe(2);
});

it('puts the finished cover pictures in the PDF', function () {
    $book = pdfBook($this, paid: true);
    $this->putJson("/api/me/books/{$book->id}/images/coverprint", ['data' => 'data:image/jpeg;base64,'.base64_encode(random_bytes(500))])->assertOk();
    $this->putJson("/api/me/books/{$book->id}/images/backprint", ['data' => 'data:image/png;base64,'.base64_encode(random_bytes(500))])->assertOk();
    $seen = '';
    BookPdf::$runner = function (array $cmd, string $dir) use (&$seen) {
        $seen = file_get_contents("{$dir}/book.typ");
        expect(is_file("{$dir}/cover.jpg"))->toBeTrue()->and(is_file("{$dir}/back.png"))->toBeTrue();
        file_put_contents("{$dir}/book.pdf", '%PDF-1.7 fake');

        return [0, ''];
    };

    $this->get("/api/me/books/{$book->id}/pdf")->assertOk();
    expect($seen)->toContain('image("cover.jpg"')->toContain('image("back.png"');
    expect($this->getJson("/api/me/books/{$book->id}")->json('data.has_print'))->toBeTrue();
});

it('says so when the PDF maker is missing or fails', function () {
    $book = pdfBook($this, paid: true);
    BookPdf::$runner = fn () => [127, 'typst: command not found'];

    $this->getJson("/api/me/books/{$book->id}/pdf")->assertStatus(503)->assertJsonPath('message', 'The PDF could not be made right now. Please try again in a moment.');
});

it('does not give one person another\'s PDF', function () {
    $book = pdfBook($this, paid: true);
    Sanctum::actingAs(User::factory()->create());

    $this->getJson("/api/me/books/{$book->id}/pdf")->assertNotFound();
});
