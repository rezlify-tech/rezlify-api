<?php

namespace App\Http\Controllers\Api;

use App\Enums\ShopStatus;
use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Models\Site;
use App\Models\SitePayment;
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
 */
class SiteController extends Controller
{
    public const PREVIEW_MINUTES = 15;

    public function nameCheck(Request $request): JsonResponse
    {
        $name = SiteNames::clean((string) $request->query('name', ''));
        $mine = $request->user('sanctum') ? Site::whereHas('shop', fn ($q) => $q->where('user_id', $request->user('sanctum')->id))->first() : null;
        $problem = SiteNames::problem($name, $mine);

        return response()->json(['name' => $name, 'available' => $problem === null, 'reason' => $problem]);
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

        $viewer = $request->user('sanctum');
        $isOwner = $viewer && $site->shop?->user_id === $viewer->id;
        $preview = $isOwner || $site->previewIsValid($request->query('preview'));

        if (! $preview && ! $site->isLive()) {
            abort(404, 'There is no webpage here yet.');
        }

        return response()->json(['data' => SitePresenter::page($site, $preview)]);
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
            $site->forceFill(['name' => $name, 'name_held_until' => now()->addHours(SiteNames::HOLD_HOURS)])->save();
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
            ['photo' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120']],
            ['photo.max' => 'Photos must be 5MB or smaller.', 'photo.image' => 'Choose a photo (JPG, PNG or WebP).'],
        );

        $stored = \App\Support\ImageStore::store($request->file('photo'), "sites/{$site->id}", 800);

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

    /* -------------------------------- helpers -------------------------------- */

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
