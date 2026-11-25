<?php

namespace App\Support;

use App\Models\Site;
use App\Models\SitePayment;
use App\Models\Shop;

/**
 * Business webpages as the owner's builder, the public page and the admin review see them.
 * The page's live content (services, portfolio, reviews…) comes from the existing shop endpoint
 * (GET /api/shops/{slug}); a store's shelves from GET /api/sites/{name}/store. This only carries
 * the webpage's own settings.
 */
class SitePresenter
{
    /** The builder: everything the owner needs, including what to pay and where. */
    public static function mine(Site $site): array
    {
        $shop = $site->shop;
        $pending = $site->pendingPayment;
        $lastPayment = $site->payments->first();
        $bank = config('rezlify.business_bank');

        return [
            'id' => $site->id,
            'state' => $site->state(),
            'name' => $site->name,
            'url' => $site->name ? $site->url() : null,
            // A name chosen but not submitted yet is held until then.
            'nameHeldUntil' => $site->submitted_at === null && $site->published_at === null ? $site->name_held_until?->toIso8601String() : null,
            'requestedName' => $site->requested_name,
            'previousName' => $site->previous_name_until?->isFuture() ? $site->previous_name : null,
            // Their held name was released after 12 hours: offer it back (if nobody took it).
            'releasedName' => $site->name === null && $site->previous_name_until === null ? $site->previous_name : null,
            'draft' => SiteContent::present($site->draft, $shop),
            'published' => SiteContent::present($site->published, $shop),
            'hasUnsubmittedChanges' => $site->hasUnsubmittedChanges(),
            // Requests from the website's form that the owner hasn't opened yet.
            'unreadRequests' => \App\Models\SiteLead::where('site_id', $site->id)->whereNull('read_at')->where('status', '!=', 'spam')->count(),
            'review' => [
                'status' => $site->review_status,
                'note' => $site->review_note,
                'submittedAt' => $site->submitted_at?->toIso8601String(),
                'reviewedAt' => $site->reviewed_at?->toIso8601String(),
            ],
            'live' => $site->isLive(),
            'publishedAt' => $site->published_at?->toIso8601String(),
            'paidUntil' => $site->paid_until?->toDateString(),
            'suspended' => $site->suspended_at ? ['reason' => $site->suspended_reason] : null,
            'domain' => $site->custom_domain ? ['name' => $site->custom_domain, 'connected' => $site->domain_verified_at !== null] : null,
            'payment' => [
                'feeNaira' => (int) AppSettings::get('site_fee_naira'),
                'periodMonths' => (int) AppSettings::get('site_period_months'),
                'reference' => $site->paymentReference(),
                'bank' => ($bank['account_number'] ?? null) ? [
                    'name' => $bank['name'],
                    'accountNumber' => $bank['account_number'],
                    'accountName' => $bank['account_name'],
                ] : null,
                // Paying opens once the page has been approved.
                'canPay' => $site->published !== null && ! $pending && $site->suspended_at === null,
                'pending' => $pending ? [
                    'requestedAt' => $pending->created_at->toIso8601String(),
                    'payerName' => $pending->payer_name,
                    'amountNaira' => $pending->amount_naira,
                ] : null,
                'lastDeclined' => ! $pending && $lastPayment?->status === SitePayment::DECLINED ? ['reason' => $lastPayment->note] : null,
            ],
            'options' => self::options($shop),
        ];
    }

    /** The choices the builder offers. */
    public static function options(Shop $shop): array
    {
        return [
            'colors' => collect(SiteContent::COLORS)->map(fn ($hex, $key) => ['key' => $key, 'hex' => $hex])->values(),
            'modes' => SiteContent::MODES,
            'layouts' => SiteContent::LAYOUTS,
            'types' => SiteContent::TYPES,
            'autoType' => SiteContent::autoType($shop),
            'sections' => SiteContent::sectionsFor($shop, SiteContent::autoType($shop)),
            'sectionsByType' => collect(SiteContent::TYPES)->mapWithKeys(fn ($t) => [$t => SiteContent::sectionsFor($shop, $t)]),
            // Their products on sale now, to pick the featured ones from.
            'listings' => $shop->listings()->where('status', \App\Enums\ListingStatus::Active)->whereNotNull('published_at')
                ->with('coverPhoto')->latest('published_at')->limit(200)->get(['id', 'title', 'price', 'shop_id'])
                ->map(fn ($l) => ['id' => $l->id, 'title' => $l->title, 'price' => (int) $l->price, 'photoUrl' => $l->coverPhoto?->url])->values(),
            'socials' => array_keys(SiteContent::SOCIALS),
            'photos' => $shop->photos->map(fn ($p) => ['id' => $p->id, 'url' => $p->url()])->values(),
            // Their Rezlify reviews with words, to choose which to feature (never edited).
            'reviews' => \App\Models\Review::where('shop_id', $shop->id)->whereNotNull('comment')->with('reviewer:id,name', 'booking:id,trade')->latest()->limit(60)->get()
                ->map(fn ($r) => ['id' => $r->id, 'rating' => $r->rating, 'comment' => $r->comment, 'name' => trim(explode(' ', (string) $r->reviewer?->name)[0] ?? 'Customer'), 'trade' => $r->booking?->tradeName()])->values(),
            'pickLimits' => SiteContent::PICK_LIMITS,
            // "Write my website with AI" shows only while AI is on.
            'aiWrite' => \App\Services\Ai\AiClient::enabled(),
            // Stock photos for their trade, for the photo picker.
            'stockPhotos' => \App\Models\StockPhoto::forShop($shop, 36),
            'nameRules' => ['min' => SiteNames::MIN, 'max' => SiteNames::MAX, 'holdHours' => SiteNames::HOLD_HOURS],
            'limits' => SiteContent::MAX,
            'storeLooks' => SiteContent::STORE_LOOKS,
            'businessLooks' => SiteContent::BUSINESS_LOOKS,
            'portfolioLooks' => SiteContent::PORTFOLIO_LOOKS,
            'collectionStyles' => SiteContent::COLLECTION_STYLES,
            'collectionLimits' => ['sections' => SiteContent::COLLECTION_MAX, 'products' => SiteContent::COLLECTION_PRODUCTS],
            // Categories they sell in, for banners that open one.
            'categories' => \App\Models\Category::query()
                ->whereIn('id', $shop->listings()->where('status', \App\Enums\ListingStatus::Active)->select('category_id'))
                ->orderBy('name')->get(['slug', 'name'])->map(fn ($c) => ['slug' => $c->slug, 'name' => $c->name])->values(),
            'ctaButtons' => SiteContent::CTA_BUTTONS,
            'style' => [
                'fonts' => SiteContent::FONTS,
                'corners' => SiteContent::CORNERS,
                'buttons' => SiteContent::BUTTONS,
                'textures' => SiteContent::TEXTURES,
                'spacings' => SiteContent::SPACINGS,
            ],
            'quickActions' => SiteContent::QUICK_ACTIONS,
            'templates' => SiteContent::TEMPLATES,
            'sectionDesigns' => SiteContent::SECTION_DESIGNS,
            'domain' => config('rezlify.sites_domain'),
        ];
    }

    /** The public page (or a preview of the draft). */
    public static function page(Site $site, bool $preview, string $version = ''): array
    {
        $shop = $site->shop;
        // Which version: the draft (owner and preview links), the one waiting for review (staff link) or the live one.
        $version = in_array($version, ['draft', 'submitted', 'published'], true) ? $version : ($preview ? 'draft' : 'published');
        $content = $site->{$version};

        return [
            'name' => $site->name,
            'mode' => $preview ? 'preview' : 'live',
            // In a preview: whether the approved version is already public.
            'isLive' => $site->isLive(),
            // A shared preview link: when it stops working.
            'previewExpiresAt' => match (true) {
                $version === 'submitted' || ($preview && $version === 'published') => $site->review_token_expires_at?->toIso8601String(),
                $preview && $site->preview_expires_at?->isFuture() => $site->preview_expires_at->toIso8601String(),
                default => null,
            },
            'reviewing' => $version === 'submitted',
            // Their own domain, once it works (for links and Google).
            'customDomain' => $site->domain_verified_at ? $site->custom_domain : null,
            'content' => SiteContent::present($content, $shop),
            'shop' => [
                'slug' => $shop->slug,
                'name' => $shop->name,
                'kind' => $shop->kind,
                'logoUrl' => $shop->logo_path ? ImageStore::url($shop->logo_path) : null,
                'place' => trim(($shop->city?->name ?? '').', '.($shop->state?->name ?? ''), ', '),
                'address' => ($content['contact']['showAddress'] ?? false) ? $shop->address : null,
                'isVerified' => (bool) $shop->user?->isVerified(),
                'isBusinessVerified' => $shop->isBusinessVerified(),
            ],
            'rezlifyUrl' => config('rezlify.web_url')."/shops/{$shop->slug}",
        ];
    }

    /** What staff check: the version waiting, next to what's live now. */
    public static function admin(Site $site): array
    {
        $shop = $site->shop;
        $pending = $site->pendingPayment;

        return [
            'id' => $site->id,
            'state' => $site->state(),
            'name' => $site->name,
            'url' => $site->name ? $site->url() : null,
            'requestedName' => $site->requested_name,
            'shop' => [
                'id' => $shop->id,
                'name' => $shop->name,
                'slug' => $shop->slug,
                'kind' => $shop->kind,
                'owner' => ['id' => $shop->user?->id, 'name' => $shop->user?->name, 'email' => $shop->user?->email],
            ],
            'submitted' => SiteContent::present($site->submitted, $shop),
            'published' => SiteContent::present($site->published, $shop),
            'submittedAt' => $site->submitted_at?->toIso8601String(),
            'review' => ['status' => $site->review_status, 'note' => $site->review_note, 'reviewedAt' => $site->reviewed_at?->toIso8601String()],
            'paidUntil' => $site->paid_until?->toDateString(),
            'reference' => $site->paymentReference(),
            'pendingPayment' => $pending ? [
                'amountNaira' => $pending->amount_naira,
                'months' => $pending->months,
                'payerName' => $pending->payer_name,
                'note' => $pending->note,
                'requestedAt' => $pending->created_at->toIso8601String(),
            ] : null,
            'suspended' => $site->suspended_at ? ['reason' => $site->suspended_reason, 'at' => $site->suspended_at->toIso8601String()] : null,
        ];
    }
}
