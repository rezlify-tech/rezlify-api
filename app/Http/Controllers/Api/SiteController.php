<?php

namespace App\Http\Controllers\Api;

use App\Enums\ShopStatus;
use App\Enums\ListingStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\ListingSummaryResource;
use App\Models\Category;
use App\Models\Listing;
use App\Models\Shop;
use App\Models\Site;
use App\Models\SitePayment;
use App\Models\User;
use App\Services\Listings\ListingSearch;
use App\Services\Sites\VercelDomains;
use App\Support\AppSettings;
use App\Support\Emails;
use App\Support\SiteContent;
use App\Support\SiteNames;
use App\Support\SitePresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Business webpages (name.rezlify.com).
 *
 *   GET   /api/sites/name-check?name=        is this name free?
 *   GET   /api/sites/{name}?preview=         the public page (or a preview: owner signed in, or a 15-minute link)
 *   GET   /api/sites/{name}/store?preview=   a store's shelves: featured, new, hot, deals, Buy now, most viewed, categories
 *   GET   /api/sites/{name}/products?q=&category=&sort=&page=   all its products, 24 a page
 *   GET   /api/sites/{name}/products/{id}    one product (photos, description, details) and more from the store
 *   GET   /api/sites/{name}/orders           signed in: my orders from this store (newest first)
 *   GET   /api/sites/{name}/orders/{reference}   signed in: one of my orders from this store, to track it
 *
 *   GET   /api/me/site                       my webpage (null if none yet) + the builder's choices
 *   POST  /api/me/site        { name }       start one: the name is held for 12 hours until submitted
 *   PATCH /api/me/site/name   { name }       change the name (before the first submission: straight away;
 *                                            after: with the next submission, and the old one forwards for 30 days)
 *   PUT   /api/me/site        { theme, headline, about, … }   save the draft (nothing goes live)
 *   POST  /api/me/site/photos multipart { photo }   a photo for the page (testimonials) → { path, url }
 *   POST  /api/me/site/submit                send the draft (and any new name) for review
 *   POST  /api/me/site/preview-link          a private link to the draft, for 15 minutes
 *   POST  /api/me/site/payment { payer_name?, note? }   "I've paid": our team confirms and it goes live
 *
 *   GET    /api/me/site/domain              their own domain: the DNS records to add, and whether it works yet
 *   PUT    /api/me/site/domain { domain }   connect one (free); DELETE /api/me/site/domain removes it
 *   GET    /api/sites/by-domain/{domain}    the live page for a connected domain (the website looks it up)
 */
class SiteController extends Controller
{
    public const PREVIEW_MINUTES = 15;

    /** Products on each store shelf. */
    public const SHELF = 10;

    public function nameCheck(Request $request): JsonResponse
    {
        $name = SiteNames::clean((string) $request->query('name', ''));
        $mine = $request->user('sanctum') ? Site::whereHas('shop', fn ($q) => $q->where('user_id', $request->user('sanctum')->id))->first() : null;
        $problem = SiteNames::problem($name, $mine);

        return response()->json(['name' => $name, 'available' => $problem === null, 'reason' => $problem]);
    }

    /** The live page for a business's own domain (www. or not). */
    public function byDomain(Request $request, string $domain): JsonResponse
    {
        $domain = preg_replace('/^www\./', '', mb_strtolower($domain));
        $name = Site::where('custom_domain', $domain)->whereNotNull('domain_verified_at')->value('name');
        abort_unless($name, 404, 'There is no webpage here yet.');

        return $this->show($request, $name);
    }

    public function show(Request $request, string $name): JsonResponse
    {
        $name = SiteNames::clean($name);
        $site = Site::with(['shop.photos', 'shop.city', 'shop.state', 'shop.user'])->where('name', $name)->first();

        if (! $site) {
            // Renamed recently: send visitors to the new address.
            $moved = Site::where('previous_name', $name)->where('previous_name_until', '>', now())->value('name');
            abort_unless($moved, 404, 'There is no webpage here yet.');

            return response()->json(['redirectTo' => $moved]);
        }

        [, $preview, $version] = $this->canSee($request, $site);

        return response()->json(['data' => SitePresenter::page($site, $preview, $version)]);
    }

    /** A store's shelves, each up to 10 products, for the sections the owner has switched on. */
    public function storeFeed(Request $request, ListingSearch $search, string $name): JsonResponse
    {
        [$site, $content, $isOwner, $viewer] = $this->visibleSite($request, $name);
        $on = collect($content['sections'])->where('on', true)->pluck('key')->all();
        $base = ['shop' => $site->shop_id, 'include_lapsed_shop' => $isOwner];
        $row = fn (array $filters, ?callable $tweak = null) => ListingSummaryResource::collection(
            tap($search->query($base + $filters, $viewer), fn ($q) => $tweak ? $tweak($q) : null)->limit(self::SHELF)->get()
        );

        $shelves = [];
        if (in_array('featured', $on, true) && $content['featured']) {
            $ids = $content['featured'];
            $picked = $search->query($base, $viewer)->whereIn('listings.id', $ids)->get()
                ->sortBy(fn ($l) => array_search($l->id, $ids, true))->values();
            $shelves['featured'] = ListingSummaryResource::collection($picked);
        }
        if (in_array('new', $on, true)) {
            $shelves['new'] = $row(['sort' => 'newest']);
        }
        if (in_array('hot', $on, true)) {
            // Only products people are actually asking about this week.
            $shelves['hot'] = $row(['sort' => 'hot'], fn ($q) => $q->whereHas('conversations', fn ($c) => $c->where('created_at', '>=', now()->subDays(7))));
        }
        if (in_array('deals', $on, true) && $content['dealsUnder']) {
            $shelves['deals'] = $row(['sort' => 'price_desc', 'max_price' => $content['dealsUnder']]);
        }
        if (in_array('buynow', $on, true)) {
            $shelves['buynow'] = $row(['sort' => 'newest', 'buy_now' => '1']);
        }
        if (in_array('popular', $on, true)) {
            $shelves['popular'] = $row(['sort' => 'popular'], fn ($q) => $q->where('views_count', '>', 0));
        }

        // Their own sections: the products still on sale, in the order they chose.
        $collections = [];
        foreach ($content['collections'] ?? [] as $c) {
            if (! in_array('col:'.$c['id'], $on, true) || ! $c['products']) {
                continue;
            }
            $ids = $c['products'];
            $found = $search->query($base, $viewer)->whereIn('listings.id', $ids)->get()
                ->sortBy(fn ($l) => array_search($l->id, $ids, true))->values();
            $collections[$c['id']] = ListingSummaryResource::collection($found);
        }

        $menu = $this->categories($site, $isOwner);

        return response()->json([
            'shelves' => $shelves,
            'collections' => (object) $collections,
            'dealsUnder' => $content['dealsUnder'],
            'categories' => in_array('categories', $on, true) ? $menu : [],
            // The store's menu: every category it sells in (whether or not the tiles are shown).
            'menu' => $menu,
            'total' => $this->visibleListings($site, $isOwner)->count(),
        ]);
    }

    /** One product on a store: everything for its page, and more from the same store. Sold ones show as sold out. */
    public function product(Request $request, string $name, string $id): JsonResponse
    {
        [$site, , $isOwner, $viewer] = $this->visibleSite($request, $name);

        $listing = Listing::query()
            ->with(Listing::DETAIL_RELATIONS)
            ->withCount('photos')
            ->when($viewer, fn ($q) => $q->withExists(['favoritedBy as is_saved' => fn ($f) => $f->where('users.id', $viewer->id)]))
            ->where('shop_id', $site->shop_id)
            ->whereIn('status', [ListingStatus::Active, ListingStatus::Sold])
            ->whereNotNull('published_at')
            ->when(! $isOwner, fn ($q) => $q->visibleToPublic())
            ->find($id);
        abort_unless($listing, 404, 'This product is no longer available.');

        // One view per visitor per product per hour (the owner doesn't count).
        if (! $isOwner && \Illuminate\Support\Facades\Cache::add('viewed:'.$listing->id.':'.($viewer?->id ?? $request->ip()), true, now()->addHour())) {
            $listing->increment('views_count');
        }

        $base = $this->visibleListings($site, $isOwner)->whereKeyNot($listing->id)->with(Listing::SUMMARY_RELATIONS)->withCount('photos');
        $related = (clone $base)->where('category_id', $listing->category_id)->latest('published_at')->limit(8)->get();
        if ($related->count() < 8) {
            $related = $related->concat((clone $base)->whereNotIn('id', $related->pluck('id'))->latest('published_at')->limit(8 - $related->count())->get());
        }

        return response()->json([
            'data' => new \App\Http\Resources\ListingDetailResource($listing),
            'soldOut' => $listing->status === ListingStatus::Sold || (int) $listing->quantity <= 0,
            // How many are left to buy (the quantity picker stops there).
            'stock' => max(0, (int) $listing->quantity),
            'related' => ListingSummaryResource::collection($related),
        ]);
    }

    /** Signed in: my orders from this store, newest first. */
    public function myOrders(Request $request, string $name): JsonResponse
    {
        [$site] = $this->visibleSite($request, $name);
        $me = $request->user('sanctum');
        abort_unless($me, 401, 'Sign in to see your orders.');

        $orders = \App\Models\Order::query()
            ->where('buyer_id', $me->id)
            ->where('seller_id', $site->shop->user_id)
            ->with(OrderController::RELATIONS)
            ->latest()
            ->limit(30)
            ->get();

        return response()->json(['data' => \App\Http\Resources\OrderResource::collection($orders)->resolve($request)]);
    }

    /** Signed in: one of my orders from this store, by its reference (RZ-…), to track it. */
    public function trackOrder(Request $request, string $name, string $reference): JsonResponse
    {
        [$site] = $this->visibleSite($request, $name);
        $me = $request->user('sanctum');
        abort_unless($me, 401, 'Sign in to track your order.');

        $order = \App\Models\Order::query()
            ->where('reference', mb_strtoupper(trim($reference)))
            ->where('buyer_id', $me->id)
            ->where('seller_id', $site->shop->user_id)
            ->with(OrderController::RELATIONS)
            ->first();
        abort_unless($order, 404, "We couldn't find that order on your account. Check the reference.");

        return response()->json(['data' => (new \App\Http\Resources\OrderResource($order))->resolve($request)]);
    }

    /** Every product on the page, with search, a category, a sort and pages of 24. */
    public function products(Request $request, ListingSearch $search, string $name): JsonResponse
    {
        [$site, , $isOwner, $viewer] = $this->visibleSite($request, $name);
        $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'category' => ['nullable', 'string', 'max:120'],
            'sort' => ['nullable', 'string', 'in:newest,price_asc,price_desc,popular,hot'],
            'buy_now' => ['nullable', 'in:1'],
            'page' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);

        $listings = $search->paginate([
            'shop' => $site->shop_id,
            'include_lapsed_shop' => $isOwner,
            'q' => $request->query('q'),
            'category' => $request->query('category'),
            'sort' => $request->query('sort', 'newest'),
            'buy_now' => $request->query('buy_now'),
        ], $viewer);

        return ListingSummaryResource::collection($listings)->additional([
            'categories' => $this->categories($site, $isOwner),
        ])->response();
    }

    public function mine(Request $request): JsonResponse
    {
        $shop = $this->myShop($request);
        $site = $shop->site()->with(['payments', 'pendingPayment'])->first();

        return response()->json([
            'data' => $site ? SitePresenter::mine($site->setRelation('shop', $shop)) : null,
            'options' => SitePresenter::options($shop),
            'open' => AppSettings::get('sites') === 'on',
            'price' => ['feeNaira' => (int) AppSettings::get('site_fee_naira'), 'periodMonths' => (int) AppSettings::get('site_period_months')],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $shop = $this->myShop($request, mustBeLive: true);
        abort_if($shop->site()->exists(), 409, 'You already have a webpage. Open it to make changes.');
        abort_unless(AppSettings::get('sites') === 'on', 403, 'New webpages are paused right now. Please check back soon.');

        $name = $this->validName($request);
        $site = new Site(['draft' => SiteContent::defaults($shop)]);
        $site->shop_id = $shop->id;
        $site->name = $name;
        $site->name_held_until = now()->addHours(SiteNames::HOLD_HOURS);
        $site->save();

        return response()->json([
            'data' => SitePresenter::mine($site->fresh(['payments', 'pendingPayment'])->setRelation('shop', $shop)),
            'message' => "{$name}.".config('rezlify.sites_domain').' is yours for '.SiteNames::HOLD_HOURS.' hours. Make it yours, then send it for review to keep it.',
        ], 201);
    }

    public function rename(Request $request): JsonResponse
    {
        [$shop, $site] = $this->mySite($request);
        $name = $this->validName($request, $site);

        if ($site->submitted_at === null && $site->published_at === null) {
            // Not submitted yet: just swap the held name.
            $site->forceFill(['name' => $name, 'name_held_until' => now()->addHours(SiteNames::HOLD_HOURS), 'previous_name' => null, 'previous_name_until' => null])->save();
            $message = "{$name}.".config('rezlify.sites_domain').' is yours for '.SiteNames::HOLD_HOURS.' hours.';
        } else {
            abort_if($name === $site->name, 422, 'That is already your address.');
            $site->forceFill(['requested_name' => $name])->save();
            $message = 'New address saved. Send your page for review, and it changes once approved. The old address forwards for '.SiteNames::FORWARD_DAYS.' days.';
        }

        return response()->json(['data' => $this->mineFresh($site, $shop), 'message' => $message]);
    }

    public function update(Request $request): JsonResponse
    {
        [$shop, $site] = $this->mySite($request);
        abort_if($site->suspended_at !== null, 403, 'This webpage is suspended. Contact support.');

        $data = $request->validate(SiteContent::rules());
        $site->forceFill(['draft' => SiteContent::merge($site->draft, $data, $shop, $site)])->save();

        return response()->json(['data' => $this->mineFresh($site, $shop), 'message' => 'Saved. Send it for review when you\'re ready.']);
    }

    /**
     * POST /api/me/site/photos  multipart { photo }: a photo for the page (a testimonial's face).
     * Returns its path to put in the draft; like everything else, it's checked with the next review.
     */
    public function uploadPhoto(Request $request): JsonResponse
    {
        [, $site] = $this->mySite($request);
        abort_if($site->suspended_at !== null, 403, 'This webpage is suspended. Contact support.');
        $request->validate(
            ['photo' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'], 'kind' => ['nullable', 'in:photo,icon,wide']],
            ['photo.max' => 'Photos must be 10MB or smaller.', 'photo.image' => 'Choose a photo (JPG, PNG or WebP).'],
        );

        // Tab icons are shown tiny, so they're kept small.
        // Big photos (the top of the page, wide sections) are kept sharp on large screens.
        $max = match ($request->input('kind')) {
            'icon' => 256,
            'wide' => 1920,
            default => 800,
        };
        $stored = \App\Support\ImageStore::store($request->file('photo'), "sites/{$site->id}", $max, $max === 256 ? 90 : 80);

        return response()->json(['path' => $stored['path'], 'url' => \App\Support\ImageStore::url($stored['path'])], 201);
    }

    public function submit(Request $request): JsonResponse
    {
        [$shop, $site] = $this->mySite($request);
        abort_if($site->suspended_at !== null, 403, 'This webpage is suspended. Contact support.');
        abort_unless($site->name, 422, 'Choose your address first.');
        // A first page whose held name has lapsed: check it's still free before taking it.
        if ($site->submitted_at === null && $site->published_at === null && $site->name_held_until?->isPast()) {
            abort_if(SiteNames::problem($site->name, $site) !== null, 409, 'Your address was released after '.SiteNames::HOLD_HOURS.' hours and someone else took it. Choose another.');
        }
        abort_unless($site->hasUnsubmittedChanges() || $site->requested_name, 422, 'There\'s nothing new to check. Make a change first.');

        $site->forceFill([
            'submitted' => $site->draft,
            'review_status' => Site::REVIEW_PENDING,
            'review_note' => null,
            'submitted_at' => now(),
            'name_held_until' => null,
        ])->save();

        Emails::siteSubmitted($site->setRelation('shop', $shop));

        return response()->json([
            'data' => $this->mineFresh($site, $shop),
            'message' => $site->isLive()
                ? 'Sent for review. Your page stays as it is until we approve the changes, usually within a working day.'
                : 'Sent for review. We\'ll email you, usually within a working day.',
        ]);
    }

    public function previewLink(Request $request): JsonResponse
    {
        [$shop, $site] = $this->mySite($request);
        abort_unless($site->name, 422, 'Choose your address first.');

        $site->forceFill(['preview_token' => Str::random(40), 'preview_expires_at' => now()->addMinutes(self::PREVIEW_MINUTES)])->save();

        return response()->json([
            'url' => $site->url().'/?preview='.$site->preview_token,
            'expiresAt' => $site->preview_expires_at->toIso8601String(),
            'message' => 'Anyone with this link can see your draft for '.self::PREVIEW_MINUTES.' minutes.',
        ]);
    }

    public function requestPayment(Request $request): JsonResponse
    {
        [$shop, $site] = $this->mySite($request);
        abort_unless($site->published !== null, 409, 'We need to approve your page first. Send it for review.');
        abort_if($site->suspended_at !== null, 403, 'This webpage is suspended. Contact support.');
        abort_if($site->pendingPayment()->exists(), 409, "We're already checking your payment. We'll email you as soon as it's confirmed.");

        $data = $request->validate([
            'payer_name' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:300'],
        ]);

        $payment = new SitePayment([
            'status' => SitePayment::REQUESTED,
            'amount_naira' => (int) AppSettings::get('site_fee_naira'),
            'months' => (int) AppSettings::get('site_period_months'),
            'payer_name' => isset($data['payer_name']) ? trim($data['payer_name']) : null,
            'note' => isset($data['note']) ? trim($data['note']) : null,
        ]);
        $payment->site_id = $site->id;
        $payment->save();

        Emails::sitePaymentRequested($site->setRelation('shop', $shop), $payment);

        return response()->json([
            'data' => $this->mineFresh($site, $shop),
            'message' => "Thanks! We'll confirm your payment and put your page live, usually within a working day.",
        ], 201);
    }

    /* ------------------------------- own domain ------------------------------- */

    public function domain(Request $request, VercelDomains $vercel): JsonResponse
    {
        [, $site] = $this->mySite($request);

        return response()->json(['data' => $this->domainStatus($site, $vercel)]);
    }

    public function connectDomain(Request $request, VercelDomains $vercel): JsonResponse
    {
        [$shop, $site] = $this->mySite($request);
        abort_if($site->suspended_at !== null, 403, 'This webpage is suspended. Contact support.');
        abort_unless($vercel->configured(), 503, "Connecting your own domain isn't available yet. Please check back soon.");

        $request->validate(['domain' => ['required', 'string', 'max:120']], ['domain.required' => 'Enter your domain, e.g. adadesigns.com']);
        $domain = self::cleanDomain((string) $request->input('domain'));
        if (! $domain) {
            throw \Illuminate\Validation\ValidationException::withMessages(['domain' => 'Enter a domain you own, e.g. adadesigns.com or shop.adadesigns.com']);
        }
        if ($domain === $site->custom_domain) {
            return response()->json(['data' => $this->domainStatus($site, $vercel)]);
        }
        if (Site::where('custom_domain', $domain)->where('id', '!=', $site->id)->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['domain' => 'That domain is already connected to another webpage.']);
        }

        $added = $vercel->add($domain);
        if (! $added['ok']) {
            throw \Illuminate\Validation\ValidationException::withMessages(['domain' => $added['message'] ?? "We couldn't connect that domain."]);
        }
        // One domain per page: the old one comes off.
        if ($site->custom_domain) {
            $vercel->remove($site->custom_domain);
        }
        $site->forceFill(['custom_domain' => $domain, 'domain_verified_at' => null])->save();

        return response()->json([
            'data' => $this->domainStatus($site, $vercel),
            'message' => 'Now add the records below where you bought your domain. It usually works within an hour.',
        ]);
    }

    public function removeDomain(Request $request, VercelDomains $vercel): JsonResponse
    {
        [, $site] = $this->mySite($request);
        if ($site->custom_domain) {
            if ($vercel->configured()) {
                $vercel->remove($site->custom_domain);
            }
            $site->forceFill(['custom_domain' => null, 'domain_verified_at' => null])->save();
        }

        return response()->json(['data' => $this->domainStatus($site, $vercel), 'message' => 'Domain removed. Your page is still at '.$site->url()]);
    }

    /** Where their domain stands, checking with Vercel (and marking it connected once it works). */
    private function domainStatus(Site $site, VercelDomains $vercel): array
    {
        $base = ['available' => $vercel->configured(), 'domain' => $site->custom_domain, 'state' => 'none', 'records' => [], 'live' => $site->isLive()];
        if (! $site->custom_domain || ! $vercel->configured()) {
            return $base;
        }

        $status = $vercel->status($site->custom_domain);
        if ($status['error'] === 'missing') {
            // Taken off Vercel some other way: add it back.
            $vercel->add($site->custom_domain);
            $status = $vercel->status($site->custom_domain);
        }
        if ($status['connected'] && ! $site->domain_verified_at) {
            $site->forceFill(['domain_verified_at' => now()])->save();
            Emails::siteDomainConnected($site);
        }

        return array_merge($base, [
            'state' => $status['connected'] ? 'connected' : ($status['error'] ? 'unknown' : 'waiting'),
            'records' => $status['records'],
            'url' => 'https://'.$site->custom_domain,
            'connectedAt' => $site->domain_verified_at?->toIso8601String(),
        ]);
    }

    /** "https://www.AdaDesigns.com/about" → adadesigns.com; null if it isn't a usable domain. */
    public static function cleanDomain(string $input): ?string
    {
        $d = mb_strtolower(trim($input));
        $d = preg_replace('#^[a-z]+://#', '', $d);
        $d = preg_replace('#[/?\#:].*$#', '', $d);
        $d = rtrim($d, '.');
        $d = preg_replace('/^www\./', '', $d);
        $sitesDomain = (string) config('rezlify.sites_domain');

        if (strlen($d) > 120 || ! preg_match('/^(?=.{4,120}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/', $d)) {
            return null;
        }
        foreach ([$sitesDomain, 'rezlify.com', 'vercel.app', 'vercel.com'] as $ours) {
            if ($d === $ours || str_ends_with($d, ".{$ours}")) {
                return null;
            }
        }

        return $d;
    }

    /* -------------------------------- helpers -------------------------------- */

    /**
     * Who may see this page: the owner (signed in) and anyone with a valid preview link see the draft;
     * a staff review link shows the version waiting for review; everyone else only a live page.
     *
     * @return array{0: bool, 1: bool, 2: string} [isOwner, preview, version: draft|submitted|published]
     */
    private function canSee(Request $request, Site $site): array
    {
        $viewer = $request->user('sanctum');
        $token = $request->query('preview');
        $token = is_string($token) ? $token : null;
        $isOwner = $viewer && $site->shop?->user_id === $viewer->id;

        if ($site->reviewLinkIsValid($token)) {
            return [$isOwner, true, $site->submitted !== null ? 'submitted' : ($site->published !== null ? 'published' : 'draft')];
        }
        $preview = $isOwner || $site->previewIsValid($token);
        abort_if(! $preview && ! $site->isLive(), 404, 'There is no webpage here yet.');

        return [$isOwner, $preview, $preview ? 'draft' : 'published'];
    }

    /** @return array{0: Site, 1: array, 2: bool, 3: ?User} the page, the version shown, isOwner, viewer */
    private function visibleSite(Request $request, string $name): array
    {
        $site = Site::with(['shop.user', 'shop.lawyer'])->where('name', SiteNames::clean($name))->first();
        abort_unless($site, 404, 'There is no webpage here yet.');
        [$isOwner, , $version] = $this->canSee($request, $site);
        $content = SiteContent::normalize($site->{$version}, $site->shop);
        abort_unless($content, 404, 'There is no webpage here yet.');

        return [$site, $content, $isOwner, $request->user('sanctum')];
    }

    private function visibleListings(Site $site, bool $isOwner)
    {
        return Listing::query()
            ->where('shop_id', $site->shop_id)
            ->where('status', ListingStatus::Active)
            ->whereNotNull('published_at')
            ->when(! $isOwner, fn ($q) => $q->visibleToPublic());
    }

    /** The categories the business sells in, biggest first, each with a count and a product photo. */
    private function categories(Site $site, bool $isOwner): array
    {
        $counts = $this->visibleListings($site, $isOwner)
            ->selectRaw('category_id, count(*) as n')->groupBy('category_id')
            ->orderByDesc('n')->limit(12)->pluck('n', 'category_id');
        if ($counts->isEmpty()) {
            return [];
        }
        $categories = Category::whereIn('id', $counts->keys())->get(['id', 'name', 'slug'])->keyBy('id');

        return $counts->map(function ($n, $id) use ($categories, $site, $isOwner) {
            $category = $categories->get($id);
            if (! $category) {
                return null;
            }
            $cover = $this->visibleListings($site, $isOwner)->where('category_id', $id)
                ->with('coverPhoto')->latest('published_at')->first()?->coverPhoto;

            return ['slug' => $category->slug, 'name' => $category->name, 'count' => (int) $n, 'photoUrl' => $cover?->url];
        })->filter()->values()->all();
    }

    private function myShop(Request $request, bool $mustBeLive = false): Shop
    {
        $shop = Shop::query()->where('user_id', $request->user()->id)->with(['photos', 'user', 'lawyer'])->first();
        abort_unless($shop, 404, 'Set up your business page first.');
        abort_if($mustBeLive && $shop->status !== ShopStatus::Active, 409, 'Your business page needs to be approved first.');

        return $shop;
    }

    /** @return array{0: Shop, 1: Site} */
    private function mySite(Request $request): array
    {
        $shop = $this->myShop($request);
        $site = $shop->site()->first();
        abort_unless($site, 404, 'Start your webpage first.');

        return [$shop, $site->setRelation('shop', $shop)];
    }

    private function mineFresh(Site $site, Shop $shop): array
    {
        return SitePresenter::mine($site->fresh(['payments', 'pendingPayment'])->setRelation('shop', $shop));
    }

    private function validName(Request $request, ?Site $site = null): string
    {
        $request->validate(['name' => ['required', 'string', 'max:40']], ['name.required' => 'Choose a name for your address.']);
        $name = SiteNames::clean($request->input('name'));
        $problem = SiteNames::problem($name, $site);
        if ($problem) {
            throw \Illuminate\Validation\ValidationException::withMessages(['name' => $problem]);
        }

        return $name;
    }
}
