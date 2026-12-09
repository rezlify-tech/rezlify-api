<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SiteSection extends Model
{
    protected $fillable = ['type', 'variant', 'position', 'is_visible', 'content', 'settings', 'link_key'];

    protected function casts(): array
    {
        return ['is_visible' => 'boolean', 'content' => 'array', 'settings' => 'array'];
    }

    public function page(): BelongsTo
    {
        return $this->belongsTo(SitePage::class, 'site_page_id');
    }

    /** Swaps the look (for example a different hero). The words and photos stay. */
    public function changeVariant(string $variant): void
    {
        $this->update(['variant' => $variant]);
    }

    /** Hides or shows the whole section without deleting it. */
    public function showOrHide(bool $visible): void
    {
        $this->update(['is_visible' => $visible]);
    }

    /** Switches one moving part on or off (marquee, animations, scrolling rails…). */
    public function setting(string $key, bool|string|int $value): void
    {
        $this->update(['settings' => array_merge($this->settings ?? [], [$key => $value])]);
    }
}
