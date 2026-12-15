<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/** A sermon book: its chapters, page design, cover and back cover. */
class SermonBook extends Model
{
    protected $table = 'sermon_books';

    /** The page designs a book can use. */
    public const DESIGNS = ['classic', 'modern', 'study', 'devotional', 'bold', 'booklet', 'novel', 'memoir', 'business', 'poetry', 'workbook', 'quoteopen'];

    /** Fonts for the pages, and the three text sizes. */
    public const FONTS = ['auto', 'serif', 'sans'];

    public const MAX_PER_PERSON = 30;

    /** What publishing a book costs, once, in naira. */
    public const PRICE_NAIRA = 1000;

    /** What it costs to publish a book, as set in the admin panel (in naira). PRICE_NAIRA is only the starting price. */
    public static function priceNaira(): int
    {
        return (int) \App\Support\AppSettings::get('book_publish_price_naira');
    }

    /** The pictures a cover can hold, each kept as one file. */
    public const SLOTS = ['photo', 'photoalt', 'bg'];

    /** The finished front and back cover pictures made by the browser for the PDF. They are not part of the cover design. */
    public const PRINT_SLOTS = ['coverprint', 'backprint'];

    public const MAX_IMAGE_BYTES = 3 * 1024 * 1024;

    protected $fillable = ['title', 'subtitle', 'author', 'design', 'settings', 'chapters', 'cover', 'back', 'audio_id'];

    protected $casts = ['free_chapters' => 'integer', 'settings' => 'array', 'chapters' => 'array', 'cover' => 'array', 'back' => 'array', 'paid_at' => 'datetime', 'share_on' => 'boolean', 'share_pdf' => 'boolean', 'ai_draft' => 'array'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** What the owner sees about this book's share link. Only a published book has one. */
    public function shareInfo(): ?array
    {
        if ($this->paid_at === null) {
            return null;
        }

        return [
            'enabled' => (bool) $this->share_on,
            'token' => $this->share_token,
            'has_pin' => $this->share_pin !== null,
            'allow_pdf' => (bool) $this->share_pdf,
            'free_chapters' => $this->free_chapters,
        ];
    }

    public function imageDir(): string
    {
        return "sermon-books/{$this->user_id}/{$this->id}";
    }

    /** The file for a cover picture, whatever its type, or null. */
    public function imagePath(string $slot): ?string
    {
        $disk = Storage::disk('local');
        foreach (['jpg', 'png', 'webp'] as $ext) {
            if ($disk->exists("{$this->imageDir()}/{$slot}.{$ext}")) {
                return "{$this->imageDir()}/{$slot}.{$ext}";
            }
        }

        return null;
    }

    public function forgetImage(string $slot): void
    {
        foreach (['jpg', 'png', 'webp'] as $ext) {
            Storage::disk('local')->delete("{$this->imageDir()}/{$slot}.{$ext}");
        }
    }

    public function forgetFiles(): void
    {
        Storage::disk('local')->deleteDirectory($this->imageDir());
    }

    public function words(): int
    {
        $n = 0;
        foreach ($this->chapters ?? [] as $c) {
            $n += str_word_count(strip_tags((string) ($c['body'] ?? '')));
        }

        return $n;
    }

    public function present(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'subtitle' => $this->subtitle,
            'author' => $this->author,
            'design' => $this->design,
            'settings' => $this->settings ?? ['accent' => '#2f6f8f', 'font' => 'auto', 'size' => 1],
            'chapters' => $this->chapters ?? [],
            'cover' => $this->cover,
            'back' => array_merge(['blurb' => '', 'bio' => '', 'church' => '', 'link' => '', 'layout' => 'auto', 'quote' => '', 'quoteBy' => '', 'isbn' => '', 'price' => ''], (array) ($this->back ?? [])),
            'audio_id' => $this->audio_id,
            'words' => $this->words(),
            'has_print' => $this->imagePath('coverprint') !== null && $this->imagePath('backprint') !== null,
            'paid' => $this->paid_at !== null,
            'made_with_ai' => (bool) ($this->getAttributes()['made_with_ai'] ?? false),
            'from_idea' => ($this->getAttributes()['ai_brief'] ?? null) !== null,
            'reads' => (int) ($this->getAttributes()['read_count'] ?? 0),
            'price' => self::priceNaira(),
            'share' => $this->shareInfo(),
            'tidy' => $this->ai_status === null ? null : [
                'status' => $this->ai_status,
                'progress' => (int) $this->ai_progress,
                'error' => $this->ai_error,
                'mode' => str_starts_with((string) $this->ai_strength, 'bkplan') ? 'planning' : (str_starts_with((string) $this->ai_strength, 'bk') ? 'writing' : 'tidy'),
                'chapters' => str_starts_with((string) $this->ai_strength, 'bk') && ! str_starts_with((string) $this->ai_strength, 'bkplan') && is_array($this->ai_draft) ? count((array) ($this->ai_draft['outline'] ?? [])) : 0,
            ],
            'transcript' => $this->transcript_status === null ? null : [
                'status' => $this->transcript_status,
                'progress' => (int) $this->transcript_progress,
                'error' => $this->transcript_error,
            ],
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
