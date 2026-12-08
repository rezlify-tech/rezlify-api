<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

class Site extends Model
{
    use HasUlids;

    protected $fillable = [
        'template_key',
        'mode',
        'colors',
        'title',
        'tagline',
        'logo_path',
        'contact',
        'name',
    ];

    protected function casts(): array
    {
        return [
            'colors' => 'array',
            'contact' => 'array',
            'published' => 'array',
            'published_at' => 'datetime',
            'domain_verified_at' => 'datetime',
            'paid_until' => 'date',
            'suspended_at' => 'datetime',
        ];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function pages(): HasMany
    {
        return $this->hasMany(SitePage::class)->orderBy('position');
    }

    public function sections(): HasManyThrough
    {
        return $this->hasManyThrough(SiteSection::class, SitePage::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(SiteProduct::class)->orderBy('position');
    }

    public function baskets(): HasMany
    {
        return $this->hasMany(SiteBasket::class);
    }

    public function socialLinks(): HasMany
    {
        return $this->hasMany(SiteSocialLink::class)->orderBy('position');
    }

    /**
     * Replaces the owner's social links with the ones given (platform => url).
     * Blank or unknown entries are dropped, so an empty field never shows an icon.
     *
     * @param  array<string, string|null>  $links
     */
    public function syncSocialLinks(array $links): void
    {
        $this->socialLinks()->delete();

        $position = 0;
        foreach ($links as $platform => $url) {
            $url = SiteSocialLink::normalise($platform, (string) $url);
            if ($url === null) {
                continue;
            }
            $this->socialLinks()->create(['platform' => $platform, 'url' => $url, 'position' => $position++]);
        }
    }

    /** The pages and sections the public may see, in order, hidden ones left out. */
    public function visibleTree(): array
    {
        return $this->pages()
            ->where('is_visible', true)
            ->with(['sections' => fn ($query) => $query->where('is_visible', true)])
            ->get()
            ->map(fn (SitePage $page) => [
                'key' => $page->key,
                'slug' => $page->slug,
                'title' => $page->title,
                'show_in_menu' => $page->show_in_menu,
                'seo_title' => $page->seo_title,
                'seo_description' => $page->seo_description,
                'sections' => $page->sections->map(fn (SiteSection $section) => [
                    'id' => $section->id,
                    'type' => $section->type,
                    'variant' => $section->variant,
                    'content' => $section->content,
                    'settings' => $section->settings ?? [],
                ])->all(),
            ])->all();
    }

    /** Takes the snapshot the public sees. Editing afterwards changes nothing until this runs again. */
    public function publish(): void
    {
        $this->forceFill([
            'published' => [
                'template_key' => $this->template_key,
                'mode' => $this->mode,
                'colors' => $this->colors ?? [],
                'title' => $this->title,
                'tagline' => $this->tagline,
                'logo_path' => $this->logo_path,
                'contact' => $this->contact ?? [],
                'social' => $this->socialLinks->map(fn (SiteSocialLink $link) => ['platform' => $link->platform, 'url' => $link->url])->all(),
                'pages' => $this->visibleTree(),
            ],
            'published_at' => now(),
        ])->save();
    }
}
