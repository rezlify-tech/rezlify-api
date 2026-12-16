<?php

namespace App\Models;

use App\Support\ImageStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/** One recording in a person's audio library. */
class SiteAudio extends Model
{
    /** Named outright: Laravel treats "audio" as uncountable and would look for `site_audio`. */
    protected $table = 'site_audios';

    /** How much one person may keep in total (the uploads and their MP3 copies). */
    public const QUOTA_BYTES = 2 * 1024 * 1024 * 1024;

    /** The biggest single recording. */
    public const MAX_BYTES = 100 * 1024 * 1024;

    protected $fillable = ['title', 'original_name', 'original_path', 'play_path', 'original_bytes', 'play_bytes', 'seconds', 'status', 'error'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isReady(): bool
    {
        return $this->status === 'ready' && filled($this->play_path);
    }

    /** Bytes this recording takes: its upload, plus the MP3 copy when that is a separate file. */
    public function bytes(): int
    {
        return (int) $this->original_bytes + ($this->play_path && $this->play_path !== $this->original_path ? (int) $this->play_bytes : 0);
    }

    /** Removes the files this recording owns. */
    public function forgetFiles(): void
    {
        $disk = Storage::disk(ImageStore::disk());
        foreach (array_unique(array_filter([$this->original_path, $this->play_path])) as $path) {
            $disk->delete($path);
        }
    }

    public function present(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'original_name' => $this->original_name,
            'status' => $this->status,
            'error' => $this->error,
            'seconds' => $this->seconds,
            'original_bytes' => (int) $this->original_bytes,
            'play_bytes' => (int) $this->play_bytes,
            // The address that plays on the website: set once the file is ready.
            'url' => $this->isReady() ? ImageStore::url($this->play_path) : null,
            // Whether the upload and the playing copy are different files, so both are worth downloading.
            'has_original' => filled($this->original_path) && $this->original_path !== $this->play_path,
            'created_at' => $this->created_at?->toIso8601String(),
            'share_token' => $this->share_token,
        ];
    }
}
