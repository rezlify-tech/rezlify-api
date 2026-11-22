<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Work handed over through Rezlify: a message, files and links.
 *   submitted → accepted (the customer confirmed, or was paid automatically)
 *   submitted → changes_requested (the customer asked for a change; a new delivery follows)
 */
class BookingDelivery extends Model
{
    public const SUBMITTED = 'submitted';

    public const ACCEPTED = 'accepted';

    public const CHANGES = 'changes_requested';

    public const MAX_FILES = 10;

    /** Per file, in kilobytes (25 MB). */
    public const MAX_FILE_KB = 25 * 1024;

    public const MAX_LINKS = 5;

    /** Rounds of changes when the quote didn't say. */
    public const DEFAULT_REVISIONS = 2;

    /** File types people hand over: documents, images, designs, video, audio, archives. */
    public const EXTENSIONS = [
        'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'csv', 'txt', 'rtf', 'odt',
        'png', 'jpg', 'jpeg', 'webp', 'gif', 'svg', 'heic',
        'psd', 'ai', 'eps', 'fig', 'xd', 'sketch',
        'mp4', 'mov', 'webm', 'mp3', 'wav', 'm4a',
        'zip', 'rar', '7z',
    ];

    protected $fillable = ['number', 'message', 'links'];

    protected function casts(): array
    {
        return ['links' => 'array', 'responded_at' => 'datetime', 'number' => 'integer'];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function files(): HasMany
    {
        return $this->hasMany(BookingDeliveryFile::class)->orderBy('id');
    }
}
