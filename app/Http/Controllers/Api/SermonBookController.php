<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SermonBook;
use App\Support\BookPdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** A person's sermon books: write them, design the pages and the cover. (Publishing and the PDF come later.) */
class SermonBookController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $list = SermonBook::where('user_id', $request->user()->id)->latest('updated_at')->get();

        return response()->json(['data' => $list->map(fn (SermonBook $b) => $b->present())->all(), 'meta' => ['limit' => SermonBook::MAX_PER_PERSON]]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'author' => ['nullable', 'string', 'max:100'],
            'audio_id' => ['nullable', 'integer'],
        ], ['title.required' => 'Give the book a title.']);

        if (SermonBook::where('user_id', $request->user()->id)->count() >= SermonBook::MAX_PER_PERSON) {
            throw ValidationException::withMessages(['title' => 'You have reached the most books you can keep. Delete one you no longer need.']);
        }

        $book = new SermonBook([
            'title' => trim($data['title']),
            'author' => isset($data['author']) ? trim($data['author']) : null,
            'audio_id' => $data['audio_id'] ?? null,
            'design' => 'classic',
            'settings' => ['accent' => '#2f6f8f', 'font' => 'auto', 'size' => 1],
            'chapters' => [],
        ]);
        $book->user_id = $request->user()->id;
        $book->save();

        return response()->json(['data' => $book->present()], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->mine($request, $id)->present()]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $book = $this->mine($request, $id);
        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:160'],
            'subtitle' => ['sometimes', 'nullable', 'string', 'max:200'],
            'author' => ['sometimes', 'nullable', 'string', 'max:100'],
            'design' => ['sometimes', 'string', 'in:'.implode(',', SermonBook::DESIGNS)],
            'settings' => ['sometimes', 'array'],
            'settings.accent' => ['sometimes', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'settings.font' => ['sometimes', 'string', 'in:'.implode(',', SermonBook::FONTS)],
            'settings.size' => ['sometimes', 'integer', 'between:0,2'],
            'settings.kind' => ['sometimes', 'string', 'in:general,memoir,teaching,sermon'],
            'chapters' => ['sometimes', 'array', 'max:60'],
            'chapters.*.id' => ['required', 'string', 'max:40'],
            'chapters.*.title' => ['nullable', 'string', 'max:160'],
            'chapters.*.body' => ['nullable', 'string', 'max:150000'],
            'cover' => ['sometimes', 'nullable', 'array'],
            'back' => ['sometimes', 'array'],
            'back.blurb' => ['nullable', 'string', 'max:700'],
            'back.bio' => ['nullable', 'string', 'max:700'],
            'back.church' => ['nullable', 'string', 'max:120'],
            'back.link' => ['nullable', 'string', 'max:200'],
            'back.layout' => ['nullable', 'string', 'in:auto,classic,centred,quote,photo,band,split'],
            'back.quote' => ['nullable', 'string', 'max:300'],
            'back.quoteBy' => ['nullable', 'string', 'max:80'],
            'back.isbn' => ['nullable', 'string', 'max:20'],
            'back.price' => ['nullable', 'string', 'max:20'],
            'back.bg' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'back.ink' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'back.accent' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'back.light' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'back.size' => ['nullable', 'integer', 'between:80,125'],
            'back.aboutLabel' => ['nullable', 'string', 'max:30'],
        ], ['title.required' => 'Give the book a title.']);

        if (isset($data['chapters'])) {
            $total = array_sum(array_map(fn ($c) => strlen((string) ($c['body'] ?? '')), $data['chapters']));
            if ($total > 500000) {
                throw ValidationException::withMessages(['chapters' => 'This book is longer than we can keep. Split it into two books.']);
            }
            $data['chapters'] = array_map(fn ($c) => ['id' => $c['id'], 'title' => (string) ($c['title'] ?? ''), 'body' => (string) ($c['body'] ?? '')], $data['chapters']);
        }

        if (array_key_exists('cover', $data) && $data['cover'] !== null) {
            $raw = json_encode($data['cover']);
            if (str_contains($raw, 'data:image') || strlen($raw) > 40000) {
                throw ValidationException::withMessages(['cover' => 'The cover pictures must be saved before the cover is.']);
            }
        }

        if (isset($data['settings'])) {
            $data['settings'] = array_merge($book->settings ?? [], $data['settings']);
        }
        if (isset($data['title'])) {
            $data['title'] = trim($data['title']);
        }

        $book->update($data);

        if (array_key_exists('cover', $data)) {
            // Pictures the cover no longer uses are removed.
            $raw = json_encode($data['cover'] ?? [], JSON_UNESCAPED_SLASHES);
            foreach (SermonBook::SLOTS as $slot) {
                if (! str_contains($raw, "/images/{$slot}?")) {
                    $book->forgetImage($slot);
                }
            }
        }

        return response()->json(['data' => $book->fresh()->present()]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $book = $this->mine($request, $id);
        $book->forgetFiles();
        $book->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    /** Keeps one cover picture. The body is {data: "data:image/...;base64,..."}. */
    public function putImage(Request $request, int $id, string $slot): JsonResponse
    {
        $book = $this->mine($request, $id);
        abort_unless(in_array($slot, [...SermonBook::SLOTS, ...SermonBook::PRINT_SLOTS], true), 404);
        $data = $request->validate(['data' => ['required', 'string']], ['data.required' => 'No picture came through.']);

        if (! preg_match('#^data:image/(jpeg|png|webp);base64,(.+)$#s', $data['data'], $m)) {
            throw ValidationException::withMessages(['data' => 'Use a JPG, PNG or WebP picture.']);
        }
        $bytes = base64_decode($m[2], true);
        if ($bytes === false || $bytes === '') {
            throw ValidationException::withMessages(['data' => 'That picture could not be read.']);
        }
        if (strlen($bytes) > SermonBook::MAX_IMAGE_BYTES) {
            throw ValidationException::withMessages(['data' => 'That picture is too big. Use one under 3 MB.']);
        }

        $ext = $m[1] === 'jpeg' ? 'jpg' : $m[1];
        $book->forgetImage($slot);
        Storage::disk('local')->put("{$book->imageDir()}/{$slot}.{$ext}", $bytes);
        $book->touch();

        return response()->json(['data' => ['url' => "/api/me/books/{$book->id}/images/{$slot}?v=".Str::lower(Str::random(8))]]);
    }

    public function getImage(Request $request, int $id, string $slot)
    {
        $book = $this->mine($request, $id);
        abort_unless(in_array($slot, [...SermonBook::SLOTS, ...SermonBook::PRINT_SLOTS], true), 404);
        $path = $book->imagePath($slot);
        abort_unless($path, 404, 'That picture is not here.');

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, max-age=31536000']);
    }

    /** The PDF. Only a published (paid) book has one. */
    public function pdf(Request $request, int $id)
    {
        $book = $this->mine($request, $id);
        if ($book->paid_at === null) {
            return response()->json(['message' => 'Publish this book to download its PDF.'], 402);
        }
        try {
            $path = BookPdf::make($book);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }

        return Storage::disk('local')->download($path, (Str::slug($book->title) ?: 'book').'.pdf', ['Content-Type' => 'application/pdf']);
    }

    private function mine(Request $request, int $id): SermonBook
    {
        return SermonBook::where('user_id', $request->user()->id)->whereKey($id)->firstOrFail();
    }
}
