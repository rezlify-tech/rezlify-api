<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\SiteOrder;
use App\Models\SitePage;
use App\Models\SiteSection;
use App\Models\SiteSocialLink;
use App\Support\ImageStore;
use App\Support\OwnerSite;
use App\Support\SiteAddress;
use App\Support\SiteSectionTypes;
use App\Support\SiteCarryOver;
use App\Support\SiteLinks;
use App\Support\SiteStarter;
use App\Support\SiteTemplates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The owner's website builder.
 *
 *   GET    /api/me/sites                                  every website this business has, and the room left for more (up to 5)
 *   DELETE /api/me/sites/{id}                             delete a website (not while it has orders)
 *   Every /api/me/site... call is about the website in the X-Site header (else the oldest one).
 *   GET    /api/me/site                                   everything being edited (404 until started)
 *   POST   /api/me/site            { template_key, mode?, title, name? }     start the website (with the design's pages and sections)
 *   PATCH  /api/me/site            { mode?, colors?, title?, tagline?, logo_path?, logo_spec?, favicon_path?, contact?, name? }
 *   PUT    /api/me/site/social     { links: { facebook: "gracechapel", whatsapp: "0814…" } }
 *   POST   /api/me/site/publish                           what the public sees becomes what is edited now
 *   POST   /api/me/site/photos     photo (one picture)    saves it for this website; answers { url } to put in a section
 *
 *   POST   /api/me/site/pages                  { title, show_in_menu? }
 *   PATCH  /api/me/site/pages/{id}             { title?, slug?, is_visible?, show_in_menu?, seo_title?, seo_description? }
 *   DELETE /api/me/site/pages/{id}             (the home page stays)
 *   POST   /api/me/site/pages/order            { ids[] }
 *
 *   POST   /api/me/site/pages/{id}/sections    { type, variant, content?, settings? }
 *   PATCH  /api/me/site/sections/{id}          { variant?, is_visible?, content?, settings? }
 *   POST   /api/me/site/sections/{id}/unlink   (stop following the other copies of this part)
 *   DELETE /api/me/site/sections/{id}
 *   POST   /api/me/site/pages/{id}/sections/order   { ids[] }
 *
 * Editing never changes the live website; only publishing does.
 */
class SiteBuilderController extends Controller
{
    /** GET /api/me/sites: every website this person has, with the room left to make more. */
    public function sites(Request $request): JsonResponse
    {
        $sites = OwnerSite::sites($request)->get();

        return response()->json(['data' => [
            'sites' => $sites->map(fn (Site $site) => [
                'id' => $site->id,
                'title' => $site->title,
                'name' => $site->name,
                'template_key' => $site->template_key,
                'logo_path' => $site->logo_path,
                'published_at' => $site->published_at?->toIso8601String(),
                'has_unpublished_changes' => $site->hasUnpublishedChanges(),
                'new_enquiries' => $site->enquiries()->whereNull('read_at')->count(),
                'order_count' => $site->orders()->count(),
                // What customers have paid online, less the fees: the business's share, in kobo.
                'earned' => \App\Support\Team::acting() === 'editor' ? 0 : (int) $site->orders()->where('payment_status', SiteOrder::PAID)->reorder()->sum('owner_amount'),
                'product_count' => $site->products()->count(),
            ])->all(),
            'limit' => \App\Support\PublishingAccess::siteLimit($request->user()),
            'can_create' => $sites->count() < \App\Support\PublishingAccess::siteLimit($request->user()),
        ]]);
    }

    /**
     * DELETE /api/me/sites/{id}
     * Removes a website with its pages, enquiries and baskets, and frees its address. Its products stay in the
     * owner's list. One that has orders
     * stays, because the orders and what is owed from them are the owner's records.
     */
    public function destroySite(Request $request, string $id): JsonResponse
    {
        $site = OwnerSite::sites($request)->whereKey($id)->firstOrFail();
        abort_if($site->orders()->exists(), 422, 'This website has orders, so it cannot be deleted: you need them for your earnings records.');

        // Any of the owner's pictures kept under this website's folder, on this website or not.
        $kept = \App\Models\SiteProduct::query()->where('user_id', $site->user_id)->get()->flatMap(fn ($product) => $product->photos ?? [])
            ->filter(fn ($path) => str_starts_with($path, "sites/{$id}/"))->values()->all();

        DB::transaction(fn () => $site->delete());

        try {
            $disk = Storage::disk(ImageStore::disk());
            // The products live on, so their pictures do too.
            $kept === [] ? $disk->deleteDirectory("sites/{$id}") : $disk->delete(array_values(array_diff($disk->allFiles("sites/{$id}"), $kept)));
        } catch (\Throwable) {
            // The pictures can be cleaned up later; the website is already gone.
        }

        return response()->json(['message' => 'Website deleted.']);
    }

    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->mySite($request)->present()]);
    }

    public function store(Request $request): JsonResponse
    {
        $siteLimit = \App\Support\PublishingAccess::siteLimit($request->user());
        abort_if(OwnerSite::sites($request)->count() >= $siteLimit, 422, 'You can have up to '.$siteLimit.' websites. Delete one to make another.');

        $data = $request->validate([
            'template_key' => ['required', 'string', Rule::in(SiteTemplates::startable())],
            'mode' => ['sometimes', Rule::in(['light', 'dark'])],
            'title' => ['required', 'string', 'max:80'],
            'name' => $this->nameRules(null),
        ]);

        $site = new Site($data + ['mode' => 'dark']);
        $site->user_id = $request->user()->id;
        $site->shop_id = OwnerSite::shop($request)?->id; // A link to their business page, when they have one.
        $site->save();
        $site->pages()->create(['key' => 'home', 'slug' => '', 'title' => 'Home', 'position' => 0]);
        SiteStarter::seed($site);
        SiteAddress::give($site); // From the business name, when they chose none.

        return response()->json(['data' => $site->fresh()->present(), 'message' => 'Your website is started.'], 201);
    }

    /**
     * POST /api/me/site/template { template_key }
     * Moves the website to another design. Pages and words come across where the new design has a place for them (what the owner wrote stays, starter words become the new design's own); the business's
     * name, address, contact details, social links, logo, products and orders stay. The old design is kept so
     * the owner can go back. The live website doesn't change until they publish.
     */
    public function changeTemplate(Request $request): JsonResponse
    {
        $site = $this->mySite($request);
        $data = $request->validate(
            ['template_key' => ['required', 'string', Rule::in(SiteTemplates::keys())]],
            ['template_key.in' => 'We don\'t have that design.'],
        );
        abort_if($data['template_key'] === $site->template_key, 422, 'That is already your design.');

        $carried = DB::transaction(function () use ($site, $data) {
            $backup = $site->designBackup();

            $site->pages()->delete();
            $site->pages()->create(['key' => 'home', 'slug' => '', 'title' => 'Home', 'position' => 0]);
            $site->forceFill(['template_key' => $data['template_key'], 'colors' => null, 'previous_design' => $backup])->save();
            $fresh = $site->fresh();
            SiteStarter::seed($fresh);

            // What the owner wrote comes with them; only starter words are replaced by the new design's own.
            $carried = SiteCarryOver::apply($fresh->fresh(), $backup);

            // Parts shown on several pages stay one thing, unless the owner had made the copies different.
            SiteLinks::relink($fresh->fresh());

            return $carried;
        });

        $message = 'Design changed.';
        if ($carried['kept'] > 0) {
            $message .= ' Your words, photos and settings came with you.';
        }
        if ($carried['left'] > 0) {
            $message .= ' '.$carried['left'].($carried['left'] === 1 ? ' part of your old design has' : ' parts of your old design have').' no place in this one; '.($carried['left'] === 1 ? 'it is' : 'they are').' saved if you go back.';
        }

        return response()->json(['data' => $site->fresh()->present(), 'message' => $message.' Your old design is saved, so you can go back any time.']);
    }

    /** POST /api/me/site/template/undo: back to the design before the last change. The one you leave is kept, so it can be undone too. */
    public function undoTemplate(Request $request): JsonResponse
    {
        $site = $this->mySite($request);
        $previous = $site->previous_design;
        abort_unless(is_array($previous) && isset($previous['pages']), 422, 'There is no earlier design to go back to.');

        DB::transaction(function () use ($site, $previous) {
            $current = $site->designBackup();
            $site->restorePages($previous['pages']);
            $site->forceFill([
                'template_key' => $previous['template_key'],
                'mode' => $previous['mode'],
                'colors' => $previous['colors'] ?: null,
                'previous_design' => $current,
            ])->save();
        });

        return response()->json(['data' => $site->fresh()->present(), 'message' => 'Back to your earlier design.']);
    }

    public function update(Request $request): JsonResponse
    {
        $site = $this->mySite($request);

        $data = $request->validate([
            'mode' => ['sometimes', Rule::in(['light', 'dark'])],
            'grain' => ['sometimes', 'nullable', Rule::in(['off', 'subtle', 'film'])],
            'colors' => ['sometimes', 'nullable', 'array'],
            'colors.*' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'title' => ['sometimes', 'string', 'max:80'],
            'tagline' => ['sometimes', 'nullable', 'string', 'max:160'],
            'logo_path' => ['sometimes', 'nullable', 'string', 'max:255'],
            'logo_spec' => ['sometimes', 'nullable', 'array', 'max:100'],
            'logo_spec.*' => ['nullable', 'max:300'],
            'favicon_path' => ['sometimes', 'nullable', 'string', 'max:255'],
            'contact' => ['sometimes', 'nullable', 'array'],
            'contact.phone' => ['nullable', 'string', 'max:30'],
            'contact.whatsapp' => ['nullable', 'string', 'max:30'],
            'contact.email' => ['nullable', 'email', 'max:160'],
            'contact.address' => ['nullable', 'string', 'max:200'],
            'contact.hours' => ['nullable', 'string', 'max:200'],
            'footer' => ['sometimes', 'nullable', 'array'],
            'footer.bg' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'footer.tagline' => ['nullable', 'string', 'max:160'],
            'footer.copyright' => ['nullable', 'string', 'max:120'],
            'footer.layout' => ['nullable', 'string', 'in:columns,centered,big'],
            'footer.show' => ['nullable', 'array'],
            'footer.show.*' => ['nullable', 'boolean'],
            'footer.links' => ['nullable', 'array', 'max:'.\App\Support\SiteFooter::MAX_LINKS],
            'footer.links.*.label' => ['nullable', 'string', 'max:40'],
            'footer.links.*.url' => ['nullable', 'string', 'max:300', 'regex:/^https?:\/\/\S+$/i'],
            'footer.badge' => ['nullable', 'array'],
            'footer.badge.hide' => ['nullable', 'boolean'],
            'footer.badge.text' => ['nullable', 'string', 'max:40'],
            'footer.badge.url' => ['nullable', 'string', 'max:300', 'regex:/^https?:\/\/\S+$/i'],
            'nav' => ['sometimes', 'nullable', 'array'],
            'nav.layout' => ['nullable', 'string', 'in:'.implode(',', \App\Support\SiteNav::LAYOUTS)],
            'nav.mobile' => ['nullable', 'string', 'in:'.implode(',', \App\Support\SiteNav::MOBILE)],
            'nav.bg' => ['nullable', 'string', 'in:'.implode(',', \App\Support\SiteNav::BARS)],
            'nav.tint' => ['nullable', 'string', 'regex:'.\App\Support\SiteNav::COLOUR],
            'nav.strength' => ['nullable', 'integer', 'min:10', 'max:100'],
            'nav.blur' => ['nullable', 'boolean'],
            'nav.ink' => ['nullable', 'string', 'regex:'.\App\Support\SiteNav::COLOUR],
            'nav.btn' => ['nullable', 'string', 'regex:'.\App\Support\SiteNav::COLOUR],
            'nav.height' => ['nullable', 'string', 'in:'.implode(',', \App\Support\SiteNav::HEIGHTS)],
            'nav.size' => ['nullable', 'string', 'in:'.implode(',', \App\Support\SiteNav::SIZES)],
            'nav.caps' => ['nullable', 'string', 'in:'.implode(',', \App\Support\SiteNav::CAPS)],
            'nav.edge' => ['nullable', 'string', 'in:'.implode(',', \App\Support\SiteNav::EDGES)],
            'nav.sticky' => ['nullable', 'boolean'],
            'nav.wide' => ['nullable', 'boolean'],
            'nav.items' => ['nullable', 'array', 'max:'.\App\Support\SiteNav::MAX_ITEMS],
            'nav.items.*.id' => ['nullable', 'string', 'max:20'],
            'nav.items.*.kind' => ['required', 'string', 'in:page,link,button'],
            'nav.items.*.icon' => ['nullable', 'string', 'max:30', 'regex:/^[a-z0-9-]+$/'],
            'nav.items.*.page' => ['nullable', 'string', 'max:60'],
            'nav.items.*.label' => ['nullable', 'string', 'max:40'],
            'nav.items.*.link' => ['nullable', 'string', 'max:300', 'regex:'.\App\Support\SiteNav::LINK_RULE],
            'nav.items.*.style' => ['nullable', 'string', 'in:filled,outline'],
            'nav.items.*.children' => ['nullable', 'array', 'max:'.\App\Support\SiteNav::MAX_CHILDREN],
            'nav.items.*.children.*.id' => ['nullable', 'string', 'max:20'],
            'nav.items.*.children.*.kind' => ['required', 'string', 'in:page,link'],
            'nav.items.*.children.*.page' => ['nullable', 'string', 'max:60'],
            'nav.items.*.children.*.label' => ['nullable', 'string', 'max:40'],
            'nav.items.*.children.*.link' => ['nullable', 'string', 'max:300', 'regex:'.\App\Support\SiteNav::LINK_RULE],
            'name' => $this->nameRules($site),
        ], [
            'colors.*.regex' => 'Colours look like #1B1B1B.',
            'footer.bg.regex' => 'The footer colour looks like #1B1B1B.',
            'footer.links.*.url.regex' => 'Footer links start with https://',
            'nav.items.*.link.regex' => 'That link does not go anywhere we can use. Pick a page or start a web address with https://',
            'nav.items.*.children.*.link.regex' => 'That link does not go anywhere we can use. Pick a page or start a web address with https://',
            'footer.badge.url.regex' => 'The badge link starts with https://',
        ]);

        if (isset($data['colors'])) {
            $unknown = array_diff(array_keys($data['colors']), SiteSectionTypes::COLOUR_KEYS);
            if ($unknown !== []) {
                throw ValidationException::withMessages(['colors' => 'You can change: '.implode(', ', SiteSectionTypes::COLOUR_KEYS).'.']);
            }
        }
        if (array_key_exists('footer', $data)) {
            $data['footer'] = \App\Support\SiteFooter::clean($data['footer']);
        }
        if (array_key_exists('nav', $data)) {
            $data['nav'] = \App\Support\SiteNav::clean($data['nav'], $site->pages()->pluck('key')->all());
        }
        if (isset($data['contact'])) {
            $data['contact'] = array_filter($data['contact'], fn ($value) => $value !== null && $value !== '');
        }

        if (array_key_exists('name', $data) && ! $data['name'] && $site->published) {
            throw ValidationException::withMessages(['name' => 'Your website is live, so it needs an address. Type a new one instead of leaving it empty.']);
        }

        $site->fill($data)->save();

        return response()->json(['data' => $site->fresh()->present()]);
    }

    public function social(Request $request): JsonResponse
    {
        $site = $this->mySite($request);

        $request->validate([
            'links' => ['present', 'array', 'max:'.count(SiteSocialLink::PLATFORMS)],
            'links.*' => ['nullable', 'string', 'max:300'],
        ]);
        $links = $request->input('links');

        $unknown = array_diff(array_keys($links), array_keys(SiteSocialLink::PLATFORMS));
        if ($unknown !== []) {
            throw ValidationException::withMessages(['links' => 'We don\'t have: '.implode(', ', $unknown).'.']);
        }

        // A value that can't become a safe link is an error the owner should see, not a silent drop.
        foreach ($links as $platform => $value) {
            if (trim((string) $value) !== '' && SiteSocialLink::normalise($platform, (string) $value) === null) {
                throw ValidationException::withMessages(["links.$platform" => 'That doesn\'t look like a valid '.$platform.' link.']);
            }
        }

        $site->syncSocialLinks($links);
        $site->touch();

        return response()->json(['data' => $site->fresh()->present()]);
    }

    public function publish(Request $request): JsonResponse
    {
        $site = $this->mySite($request);
        SiteAddress::give($site);
        abort_unless($site->name, 422, 'Choose your website address first.');
        // A website that ran out of time is switched off too, but paying brings it back, so it is not a dead end here.
        abort_if($site->suspended_at && $site->suspended_reason !== 'expired', 403, 'Your website is switched off. Contact us to find out why.');

        $hasVisibleSection = $site->sections()->where('site_sections.is_visible', true)->exists();
        abort_unless($hasVisibleSection, 422, 'Add at least one section before publishing.');

        if (! \App\Support\PublishingAccess::covered($site, $request->user()) || \App\Support\PublishingAccess::isExpired($site)) {
            return response()->json([
                'message' => 'Pay ₦'.number_format(\App\Support\PublishingAccess::priceNaira()).' to put your website live for '.\App\Support\PublishingAccess::MONTHS.' months.',
                'payment_required' => true,
                'price' => \App\Support\PublishingAccess::priceNaira(),
                'months' => \App\Support\PublishingAccess::MONTHS,
            ], 402);
        }

        $site->publish();

        return response()->json(['data' => $site->fresh()->present(), 'message' => 'Your website is live.']);
    }

    /* ---------------------------------- pages --------------------------------- */

    public function storePage(Request $request): JsonResponse
    {
        $site = $this->mySite($request);
        if ($site->pages()->count() >= SiteSectionTypes::MAX_PAGES) {
            throw ValidationException::withMessages(['title' => 'You can have up to '.SiteSectionTypes::MAX_PAGES.' pages.']);
        }

        $data = $request->validate([
            'title' => ['required', 'string', 'max:80'],
            'show_in_menu' => ['sometimes', 'boolean'],
        ]);

        $slug = $this->freeSlug($site, Str::slug($data['title']) ?: 'page');
        $page = $site->pages()->create($data + [
            'key' => $slug,
            'slug' => $slug,
            'position' => (int) $site->pages()->max('position') + 1,
        ]);
        $site->touch();

        return response()->json(['data' => $site->fresh()->present(), 'created' => $page->id], 201);
    }

    public function updatePage(Request $request, int $id): JsonResponse
    {
        $site = $this->mySite($request);
        $page = $site->pages()->whereKey($id)->firstOrFail();

        $data = $request->validate([
            'title' => ['sometimes', 'string', 'max:80'],
            'slug' => ['sometimes', 'string', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/', 'max:60'],
            'is_visible' => ['sometimes', 'boolean'],
            'show_in_menu' => ['sometimes', 'boolean'],
            'menu_parent' => ['sometimes', 'nullable', 'string', 'max:30'],
            'seo_title' => ['sometimes', 'nullable', 'string', 'max:70'],
            'seo_description' => ['sometimes', 'nullable', 'string', 'max:160'],
        ]);

        if ($page->key === 'home') {
            // The home page is always the front door: it keeps its address and stays on.
            unset($data['slug']);
            if (($data['is_visible'] ?? true) === false) {
                throw ValidationException::withMessages(['is_visible' => 'The home page can\'t be hidden.']);
            }
        } elseif (isset($data['slug']) && $site->pages()->where('slug', $data['slug'])->whereKeyNot($page->id)->exists()) {
            throw ValidationException::withMessages(['slug' => 'Another page already uses that address.']);
        }

        if (array_key_exists('menu_parent', $data)) {
            $data['menu_parent'] = $data['menu_parent'] === '' ? null : $data['menu_parent'];
            if ($data['menu_parent'] !== null) {
                $parent = $site->pages()->where('key', $data['menu_parent'])->first();
                if ($page->key === 'home' || ! $parent || $parent->is($page) || $parent->key === 'home' || $parent->menu_parent !== null) {
                    throw ValidationException::withMessages(['menu_parent' => 'Choose another page to put this under.']);
                }
                if ($site->pages()->where('menu_parent', $page->key)->exists()) {
                    throw ValidationException::withMessages(['menu_parent' => 'This page has pages under it, so it can\'t go under another page.']);
                }
            }
        }

        $page->update($data);
        $site->touch();

        return response()->json(['data' => $site->fresh()->present()]);
    }

    public function destroyPage(Request $request, int $id): JsonResponse
    {
        $site = $this->mySite($request);
        $page = $site->pages()->whereKey($id)->firstOrFail();
        abort_if($page->key === 'home', 422, 'The home page can\'t be removed.');

        $site->pages()->where('menu_parent', $page->key)->update(['menu_parent' => null]);
        $page->delete();
        $site->touch();

        return response()->json(['data' => $site->fresh()->present()]);
    }

    public function orderPages(Request $request): JsonResponse
    {
        $site = $this->mySite($request);
        $ids = $this->idList($request);

        $mine = $site->pages()->pluck('id')->all();
        $this->assertSameSet($ids, $mine);

        foreach ($ids as $position => $id) {
            $site->pages()->whereKey($id)->update(['position' => $position]);
        }
        $site->touch();

        return response()->json(['data' => $site->fresh()->present()]);
    }

    /* -------------------------------- sections -------------------------------- */

    public function storeSection(Request $request, int $id): JsonResponse
    {
        $site = $this->mySite($request);
        $page = $site->pages()->whereKey($id)->firstOrFail();

        if ($page->sections()->count() >= SiteSectionTypes::MAX_SECTIONS_PER_PAGE) {
            throw ValidationException::withMessages(['type' => 'This page is full. Remove a section to add another.']);
        }

        $data = $request->validate([
            'type' => ['required', Rule::in(SiteSectionTypes::TYPES)],
            'variant' => ['required', 'string', 'regex:/^[a-z0-9-]{1,30}$/'],
            'content' => ['sometimes', 'array'],
            'settings' => ['sometimes', 'array', 'max:20'],
        ]);
        if (isset($data['content'])) {
            $data['content'] = \App\Support\SectionRich::clean($data['content']);
        }
        $this->checkSize($data['content'] ?? []);
        $this->checkSettings($data['settings'] ?? []);

        $page->sections()->create([
            'type' => $data['type'],
            'variant' => $data['variant'],
            'content' => $data['content'] ?? [],
            'settings' => $data['settings'] ?? [],
            'position' => (int) $page->sections()->max('position') + 1,
        ]);
        $site->touch();

        return response()->json(['data' => $site->fresh()->present()], 201);
    }

    public function updateSection(Request $request, int $id): JsonResponse
    {
        $site = $this->mySite($request);
        $section = $this->mySection($site, $id);

        $data = $request->validate([
            'variant' => ['sometimes', 'string', 'regex:/^[a-z0-9-]{1,30}$/'],
            'is_visible' => ['sometimes', 'boolean'],
            'content' => ['sometimes', 'array'],
            'settings' => ['sometimes', 'array', 'max:20'],
        ]);
        if (isset($data['content'])) {
            $data['content'] = \App\Support\SectionRich::clean($data['content']);
        }
        $this->checkSize($data['content'] ?? []);
        $this->checkSettings($data['settings'] ?? []);

        // Settings are merged, so switching off one moving part leaves the others alone.
        if (array_key_exists('settings', $data)) {
            $data['settings'] = array_merge($section->settings ?? [], $data['settings']);
        }

        // A different look can ask for different fields, so it stops being a copy of the others.
        if (isset($data['variant']) && $data['variant'] !== $section->variant) {
            $data['link_key'] = null;
        }

        $section->update($data);
        if (array_key_exists('content', $data)) {
            SiteLinks::spread($section->fresh());
        }
        $site->touch();

        return response()->json(['data' => $site->fresh()->present()]);
    }

    /** POST /api/me/site/sections/{id}/unlink: this copy stops following the others and keeps what it says now. */
    public function unlinkSection(Request $request, int $id): JsonResponse
    {
        $site = $this->mySite($request);
        $this->mySection($site, $id)->update(['link_key' => null]);
        $site->touch();

        return response()->json(['data' => $site->fresh()->present()]);
    }

    /** One picture for a section. The address it answers with is what the section keeps. */
    public function photo(Request $request): JsonResponse
    {
        $site = $this->mySite($request);

        $request->validate(
            ['photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192']],
            ['photo.image' => 'That file is not a picture. Use a JPG, PNG or WebP.', 'photo.mimes' => 'That file is not a picture. Use a JPG, PNG or WebP.', 'photo.max' => 'A photo can be up to 8 MB.'],
        );

        $saved = ImageStore::store($request->file('photo'), "sites/{$site->id}/sections");

        return response()->json(['data' => ['url' => ImageStore::url($saved['path']), 'width' => $saved['width'], 'height' => $saved['height']]], 201);
    }

    public function destroySection(Request $request, int $id): JsonResponse
    {
        $site = $this->mySite($request);
        $this->mySection($site, $id)->delete();
        $site->touch();

        return response()->json(['data' => $site->fresh()->present()]);
    }

    public function orderSections(Request $request, int $id): JsonResponse
    {
        $site = $this->mySite($request);
        $page = $site->pages()->whereKey($id)->firstOrFail();
        $ids = $this->idList($request);

        $this->assertSameSet($ids, $page->sections()->pluck('id')->all());

        foreach ($ids as $position => $sectionId) {
            $page->sections()->whereKey($sectionId)->update(['position' => $position]);
        }
        $site->touch();

        return response()->json(['data' => $site->fresh()->present()]);
    }

    /* --------------------------------- helpers -------------------------------- */

    private function mySite(Request $request): Site
    {
        return OwnerSite::resolve($request);
    }

    private function mySection(Site $site, int $id): SiteSection
    {
        return $site->sections()->where('site_sections.id', $id)->firstOrFail();
    }

    private function nameRules(?Site $site): array
    {
        return [
            $site ? 'sometimes' : 'nullable',
            'nullable',
            'bail',
            'string',
            'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/',
            'min:3',
            'max:30',
            function (string $attribute, mixed $value, \Closure $fail) use ($site) {
                if (SiteAddress::taken((string) $value, $site)) {
                    $fail($value.'.rezlify.com is taken. '.SiteAddress::free((string) $value, $site).'.rezlify.com is free.');
                }
            },
        ];
    }

    private function freeSlug(Site $site, string $slug): string
    {
        $candidate = $slug;
        $n = 2;
        while ($site->pages()->where(fn ($q) => $q->where('slug', $candidate)->orWhere('key', $candidate))->exists()) {
            $candidate = $slug.'-'.$n++;
        }

        return $candidate;
    }

    /** @return array<int, int> */
    private function idList(Request $request): array
    {
        $request->validate(['ids' => ['required', 'array', 'max:60'], 'ids.*' => ['integer']]);

        return array_map('intval', $request->input('ids'));
    }

    private function assertSameSet(array $given, array $mine): void
    {
        sort($given);
        sort($mine);
        if ($given !== $mine) {
            throw ValidationException::withMessages(['ids' => 'The list must have each item exactly once.']);
        }
    }

    private function checkSize(array $content): void
    {
        if (strlen((string) json_encode($content)) > SiteSectionTypes::MAX_CONTENT_BYTES) {
            throw ValidationException::withMessages(['content' => 'This section holds too much. Shorten it or split it in two.']);
        }
    }

    /** Settings are small on/off or choice values: marquee, animations, rail… */
    private function checkSettings(array $settings): void
    {
        foreach ($settings as $key => $value) {
            if (! is_string($key) || ! preg_match('/^[a-z0-9_]{1,30}$/', $key) || ! (is_bool($value) || is_int($value) || (is_string($value) && strlen($value) <= 40))) {
                throw ValidationException::withMessages(['settings' => 'Options are simple on/off or short choices.']);
            }
        }
    }
}
