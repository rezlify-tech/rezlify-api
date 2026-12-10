<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A temporary, shareable link to a website's draft. See the site_previews migration. */
class SitePreview extends Model
{
    /** The longest a link may last, in minutes. */
    public const MAX_MINUTES = 60;

    protected $fillable = ['token', 'expires_at'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime'];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function isActive(): bool
    {
        return $this->expires_at->isFuture();
    }

    public function present(): array
    {
        return ['token' => $this->token, 'expires_at' => $this->expires_at->toIso8601String()];
    }
}
