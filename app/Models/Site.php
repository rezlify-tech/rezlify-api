<?php

namespace App\Models;

use App\Support\SiteLinks;
use App\Support\SiteSamples;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Arr;

class Site extends Model
{
    use HasUlids;

    protected $fillable = [
        'template_key',
        'mode',
        'grain',
        'colors',
        'title',
        'tagline',
        'logo_path',
        'logo_spec',
        'favicon_path',
        'contact',
        'footer',
        'nav',
        'name',
    ];

    protected function casts(): array
    {
        return [
            'colors' => 'array',
            'contact' => 'array',
            'logo_spec' => 'array',
            'footer' => 'array',
            'nav' => 'array',
            'delivery' => 'array',
            'online_payments' => 'boolean',
            'kitchen' => 'array',
            'published' => 'array',
            'previous_design' => 'array',
            'published_at' => 'datetime',
            'domain_verified_at' => 'datetime',
            'paid_until' => 'date',
            'suspended_at' => 'datetime',
        ];
    }

    /** Anything made through a business still gets its owner, so older code that makes a site that way keeps working. */
    protected static function booted(): void
    {
        static::creating(function (self $site) {
            if (! $site->user_id && $site->shop_id) {
                $site->user_id = Shop::whereKey($site->shop_id)->value('user_id');
            }
        });
        static::updated(function (self $site) {
            if ($site->wasChanged('name')) {
                \App\Support\SiteAddress::changed($site, $site->getOriginal('name'));
            }
        });
    }

    /** The account that owns this website. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The business page it was made from, if any. A website does not need one. */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /** A page of this website as visitors reach it, e.g. https://gracechapel.rezlify.com/shop/order */
    public function publicUrl(string $path = ''): string
    {
        return str_replace('{name}', (string) $this->name, rtrim((string) config('rezlify.site_orders.site_url'), '/')).$path;
    }

    public function pages(): HasMany
    {
        return $this->hasMany(SitePage::class)->orderBy('position');
    }

    public function sections(): HasManyThrough
    {
        return $this->hasManyThrough(SiteSection::class, SitePage::class);
    }

    public function previews(): HasMany
    {
        return $this->hasMany(SitePreview::class);
    }

    /** Where a product's place in one website's order is kept. */
    public const PRODUCT_SORT = 'site_product_placements.sort';

    /** The products on this website. One product can be on several. */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(SiteProduct::class, 'site_product_placements')
            ->using(SiteProductPlacement::class)->withPivot('sort')->orderBy(self::PRODUCT_SORT);
    }

    public function baskets(): HasMany
    {
        return $this->hasMany(SiteBasket::class);
    }

    public function galleries(): HasMany
    {
        return $this->hasMany(SiteGallery::class)->latest();
    }

    public function enquiries(): HasMany
    {
        return $this->hasMany(SiteEnquiry::class)->latest();
    }

    public function orders(): HasMany
    {
        return $this->hasMany(SiteOrder::class)->latest();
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

    /** Everything the owner edits: all pages and sections, hidden ones included. */
    public function present(): array
    {
        $pages = $this->pages()->with('sections')->get();
        $shared = SiteLinks::sharedWith($pages);

        return [
            'id' => $this->id,
            'old_names' => SiteOldName::query()->where('site_id', $this->id)->orderByDesc('updated_at')->pluck('name')->all(),
            'template_key' => $this->template_key,
            'mode' => $this->mode,
            'grain' => $this->grain,
            'colors' => $this->colors ?? [],
            'title' => $this->title,
            'tagline' => $this->tagline,
            'logo_path' => $this->logo_path,
            'logo_spec' => $this->logo_spec,
            'favicon_path' => $this->favicon_path,
            'contact' => $this->contact ?? [],
            'footer' => $this->footer,
            'nav' => $this->nav,
            'name' => $this->name,
            'published_at' => $this->published_at?->toIso8601String(),
            'has_unpublished_changes' => $this->hasUnpublishedChanges(),
            'previous_template_key' => $this->previous_design['template_key'] ?? null,
            'new_enquiries' => $this->enquiries()->whereNull('read_at')->count(),
            'product_count' => $this->products()->count(),
            'social' => $this->socialLinks->map(fn (SiteSocialLink $link) => ['platform' => $link->platform, 'url' => $link->url])->all(),
            'pages' => $pages->map(fn (SitePage $page) => [
                'id' => $page->id,
                'key' => $page->key,
                'slug' => $page->slug,
                'title' => $page->title,
                'position' => $page->position,
                'is_visible' => $page->is_visible,
                'show_in_menu' => $page->show_in_menu,
                'menu_parent' => $page->menu_parent,
                'seo_title' => $page->seo_title,
                'seo_description' => $page->seo_description,
                'sections' => $page->sections->map(fn (SiteSection $section) => [
                    'id' => $section->id,
                    'type' => $section->type,
                    'variant' => $section->variant,
                    'position' => $section->position,
                    'is_visible' => $section->is_visible,
                    'content' => $section->content,
                    'settings' => $section->settings ?? [],
                    'link_key' => $section->link_key,
                    'shared_with' => $shared[$section->id] ?? [],
                    'sample_rows' => SiteSamples::count($section->type, $section->content),
                ])->all(),
            ])->all(),
        ];
    }

    /** The whole design as it is now: which one, its colours, and every page and section with the owner's words. Used to go back. */
    public function designBackup(): array
    {
        return [
            'template_key' => $this->template_key,
            'mode' => $this->mode,
            'colors' => $this->colors ?? [],
            'pages' => $this->pages()->with('sections')->get()->map(fn (SitePage $page) => [
                'key' => $page->key,
                'slug' => $page->slug,
                'title' => $page->title,
                'position' => $page->position,
                'is_visible' => $page->is_visible,
                'show_in_menu' => $page->show_in_menu,
                'menu_parent' => $page->menu_parent,
                'seo_title' => $page->seo_title,
                'seo_description' => $page->seo_description,
                'sections' => $page->sections->map(fn (SiteSection $section) => [
                    'type' => $section->type,
                    'variant' => $section->variant,
                    'position' => $section->position,
                    'is_visible' => $section->is_visible,
                    'content' => $section->content,
                    'settings' => $section->settings ?? [],
                    'link_key' => $section->link_key,
                ])->all(),
            ])->all(),
        ];
    }

    /** Replaces every page and section with the ones in a backup made by designBackup(). */
    public function restorePages(array $pages): void
    {
        $this->pages()->delete();

        foreach ($pages as $page) {
            $row = $this->pages()->create(Arr::only($page, ['key', 'slug', 'title', 'position', 'is_visible', 'show_in_menu', 'menu_parent', 'seo_title', 'seo_description']));
            foreach ($page['sections'] ?? [] as $section) {
                $row->sections()->create(Arr::only($section, ['type', 'variant', 'position', 'is_visible', 'content', 'settings', 'link_key']));
            }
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
                'menu_parent' => $page->menu_parent,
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

    /** What the public would see if the owner published right now. */
    public function snapshot(): array
    {
        return [
            'template_key' => $this->template_key,
            'mode' => $this->mode,
            ...($this->grain ? ['grain' => $this->grain] : []),
            'colors' => $this->colors ?? [],
            'title' => $this->title,
            'tagline' => $this->tagline,
            'logo_path' => $this->logo_path,
            'favicon_path' => $this->favicon_path,
            'contact' => $this->contact ?? [],
            ...($this->footer ? ['footer' => $this->footer] : []),
            ...($this->nav ? ['nav' => $this->nav] : []),
            'social' => $this->socialLinks()->get()->map(fn (SiteSocialLink $link) => ['platform' => $link->platform, 'url' => $link->url])->all(),
            'pages' => $this->visibleTree(),
        ];
    }

    /** True when editing has changed something the public doesn't see yet. */
    public function hasUnpublishedChanges(): bool
    {
        return $this->published === null
            || json_encode(self::canonical($this->snapshot())) !== json_encode(self::canonical($this->published));
    }

    /** Sorts object keys at every level (the database may store them in another order); lists keep their order. */
    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map(fn ($item) => self::canonical($item), $value);
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    /** Takes the snapshot the public sees. Editing afterwards changes nothing until this runs again. */
    public function publish(): void
    {
        $this->forceFill(['published' => $this->snapshot(), 'published_at' => now()])->save();
    }
}
