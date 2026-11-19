<?php

namespace App\Http\Controllers\Api;

use App\Enums\ShopStatus;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\City;
use App\Models\Shop;
use App\Models\ShopRenewal;
use App\Models\State;
use App\Support\AppSettings;
use App\Support\BusinessSubscription;
use App\Support\Emails;
use App\Support\ImageStore;
use App\Support\Trades;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * The signed-in person's business account (shop):
 *   GET  /api/me/business  their request or shop, plus the price
 *   POST /api/me/business  apply (multipart), or apply again after a rejection.
 *                          kind=shop (sells items: categories[]) or kind=artisan (a service:
 *                          trade, extra_trades[], service_modes[], travel_km, years_experience)
 *   POST /api/me/business/renewal  "I've paid by transfer": asks an admin to confirm and renew
 *   POST /api/me/business/services an approved business adds services (becomes an artisan too):
 *                          trade, extra_trades[], service_modes[], travel_km, years_experience.
 *                          Staff check them before they show among artisans.
 * An admin approves each one by hand.
 */
class BusinessController extends Controller
{
    public const MIN_PHOTOS = 3;

    public const MAX_PHOTOS = 10;

    public function show(Request $request): JsonResponse
    {
        $shop = $request->user()->shop()->with(['photos', 'state', 'city'])->first();

        return response()->json(['data' => [
            'shop' => $shop ? $this->present($shop) : null,
            'pricing' => [
                // Off: business accounts are free for now; don't show prices or end dates.
                'subscriptionsOn' => AppSettings::subscriptionsOn(),
                'trialMonths' => (int) AppSettings::get('business_trial_months'),
                'periodMonths' => (int) AppSettings::get('business_period_months'),
                'feeNaira' => (int) AppSettings::get('business_fee_naira'),
            ],
        ]]);
    }

    public function apply(Request $request): JsonResponse
    {
        $me = $request->user();
        if (! $me->isActive()) {
            abort(403, 'Your account cannot do this right now. Please contact support.');
        }

        $existing = $me->shop()->first();
        if ($existing && $existing->status !== ShopStatus::Rejected) {
            abort(409, $existing->status === ShopStatus::Pending
                ? 'Your request is already being reviewed. We\'ll email you when it\'s done.'
                : 'You already have a business account.');
        }

        $rootSlugs = Category::query()->roots()->active()->pluck('slug')->all();
        // Artisans and professionals both offer services; only the kind they started as differs.
        $artisan = in_array($request->input('kind'), [Shop::KIND_ARTISAN, Shop::KIND_PROFESSIONAL], true);

        $data = $request->validate([
            'kind' => ['nullable', Rule::in([Shop::KIND_SHOP, Shop::KIND_ARTISAN, Shop::KIND_PROFESSIONAL])],
            'name' => ['required', 'string', 'min:3', 'max:80'],
            'description' => ['required', 'string', 'min:30', 'max:1000'],
            // Shops: what they sell. Artisans: their trade instead.
            'categories' => [Rule::requiredIf(! $artisan), 'array', 'min:1', 'max:3'],
            'categories.*' => ['string', Rule::in($rootSlugs)],
            'trade' => [Rule::requiredIf($artisan), 'nullable', 'string', Rule::in(Trades::slugs())],
            'extra_trades' => ['nullable', 'array', 'max:'.Trades::MAX_EXTRA],
            'extra_trades.*' => ['string', 'distinct', Rule::in(Trades::slugs())],
            'service_modes' => [Rule::requiredIf($artisan), 'array', 'min:1'],
            'service_modes.*' => ['string', 'distinct', Rule::in(Trades::MODES)],
            'travel_km' => ['nullable', 'integer', 'between:1,100'],
            'years_experience' => ['nullable', 'integer', 'between:0,60'],
            'state' => ['required', 'string', 'exists:states,slug'],
            'city' => ['required', 'string', 'max:80'],
            'address' => ['required', 'string', 'min:5', 'max:200'],
            'landmark' => ['nullable', 'string', 'max:120'],
            // Pinned while standing in the shop. Roughly Nigeria, so a wrong pin can't land abroad.
            'latitude' => ['nullable', 'numeric', 'between:4,14', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:2.5,15', 'required_with:latitude'],
            'opening_hours' => ['nullable', 'string', 'max:120'],
            'cac_number' => ['nullable', 'string', 'regex:/^(RC|BN|IT)?\s?-?\d{4,9}$/i'],
            'cac_document' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:5120', 'required_with:cac_number'],
            'photos' => ['required', 'array', 'min:'.self::MIN_PHOTOS, 'max:'.self::MAX_PHOTOS],
            'photos.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'cover' => ['required', 'integer', 'min:0'],
            'storefront' => ['required', 'integer', 'min:0'],
        ], [
            'name.required' => 'Enter your business name.',
            'description.min' => 'Tell buyers a little more about your business (at least 30 characters).',
            'categories.required' => 'Pick what your business mainly sells.',
            'trade.required' => 'Pick your main trade, e.g. Barber or Tailor.',
            'extra_trades.max' => 'You can add up to :max more trades.',
            'service_modes.required' => 'Choose how you work with customers.',
            'travel_km.between' => 'Choose how far you travel, between 1 and 100 km.',
            'address.required' => 'Enter your shop address.',
            'cac_number.regex' => 'Enter the CAC number as it appears on your certificate, e.g. RC 1234567 or BN 1234567.',
            'cac_document.required_with' => 'Add a photo or PDF of your CAC certificate, or leave the CAC number empty.',
            'photos.required' => 'Add photos of your shop.',
            'photos.min' => 'Add at least :min photos of your shop, including the storefront.',
            'photos.max' => 'You can add up to :max photos.',
            'photos.*.max' => 'Each photo must be 10MB or smaller.',
        ]);

        $state = State::where('slug', $data['state'])->firstOrFail();
        $city = City::where('state_id', $state->id)->where('slug', Str::slug($data['city']))->first();
        $photoCount = count($data['photos']);

        $errors = [];
        if (! $city) {
            $errors['city'] = 'Choose a city in the selected state.';
        }
        if ($data['cover'] >= $photoCount) {
            $errors['cover'] = 'Pick which photo is the cover.';
        }
        if ($data['storefront'] >= $photoCount) {
            $errors['storefront'] = $artisan ? 'Pick which photo shows your workshop or you at work.' : 'Pick which photo shows your storefront.';
        }
        if ($artisan) {
            if (in_array($data['trade'], $data['extra_trades'] ?? [], true)) {
                $errors['extra_trades'] = 'Your main trade is already included. Pick different ones.';
            }
            if (in_array('home', $data['service_modes'] ?? [], true) && empty($data['travel_km'])) {
                $errors['travel_km'] = 'Choose how far you can travel to customers.';
            }
        }
        $nameTaken = Shop::query()
            ->whereRaw('lower(name) = ?', [mb_strtolower(trim($data['name']))])
            ->whereIn('status', [ShopStatus::Pending, ShopStatus::Active])
            ->when($existing, fn ($q) => $q->whereKeyNot($existing->id))
            ->exists();
        if ($nameTaken) {
            $errors['name'] = 'Another business on Rezlify already uses this name. Add your area, e.g. "Mama Tee Fabrics Akure".';
        }
        if ($errors) {
            return response()->json(['message' => reset($errors), 'errors' => array_map(fn ($e) => [$e], $errors)], 422);
        }

        $shop = DB::transaction(function () use ($me, $existing, $data, $state, $city, $request, $artisan) {
            $shop = $existing ?? new Shop(['name' => trim($data['name'])]);
            $shop->user_id = $me->id;
            $shop->fill([
                'name' => trim($data['name']),
                'description' => trim($data['description']),
                'kind' => $artisan ? ($data['kind'] ?? Shop::KIND_ARTISAN) : Shop::KIND_SHOP,
                'categories' => $artisan ? [] : array_values(array_unique($data['categories'])),
                'trade' => $artisan ? $data['trade'] : null,
                'extra_trades' => $artisan ? array_values($data['extra_trades'] ?? []) : null,
                'service_modes' => $artisan ? array_values(array_intersect(Trades::MODES, $data['service_modes'])) : null,
                'travel_km' => $artisan && in_array('home', $data['service_modes'], true) ? (int) $data['travel_km'] : null,
                'years_experience' => $artisan && isset($data['years_experience']) ? (int) $data['years_experience'] : null,
                // Services are checked together with the business when it's reviewed.
                'services_status' => $artisan ? Shop::SERVICES_PENDING : null,
                'services_reason' => null,
                'services_submitted_at' => $artisan ? now() : null,
                'state_id' => $state->id,
                'city_id' => $city->id,
                'address' => trim($data['address']),
                'landmark' => isset($data['landmark']) ? trim($data['landmark']) : null,
                'latitude' => $data['latitude'] ?? null,
                'longitude' => $data['longitude'] ?? null,
                'opening_hours' => isset($data['opening_hours']) ? trim($data['opening_hours']) : null,
                'cac_number' => isset($data['cac_number']) ? strtoupper(preg_replace('/\s+|-/', ' ', trim($data['cac_number']))) : null,
            ]);
            $shop->status = ShopStatus::Pending;
            $shop->rejection_reason = null;
            $shop->submitted_at = now();
            $shop->save();

            // A new application replaces the old photos and CAC document.
            foreach ($shop->photos as $old) {
                Storage::disk(ImageStore::disk())->delete($old->path);
            }
            $shop->photos()->delete();

            foreach ($request->file('photos') as $i => $file) {
                $stored = ImageStore::store($file, "shops/{$shop->id}", 1800, 82);
                $shop->photos()->create([
                    'path' => $stored['path'],
                    'width' => $stored['width'],
                    'height' => $stored['height'],
                    'is_cover' => $i === (int) $data['cover'],
                    'is_storefront' => $i === (int) $data['storefront'],
                    'sort_order' => $i,
                ]);
            }

            if ($request->hasFile('cac_document')) {
                if ($shop->cac_document_path) {
                    Storage::disk('local')->delete($shop->cac_document_path);
                }
                // Private disk: only admins can open it.
                $shop->cac_document_path = $request->file('cac_document')->store("cac/{$shop->id}", 'local');
                $shop->cac_verified_at = null;
                $shop->save();
            } elseif (! $shop->cac_number && $shop->cac_document_path) {
                Storage::disk('local')->delete($shop->cac_document_path);
                $shop->cac_document_path = null;
                $shop->save();
            }

            return $shop;
        });

        $shop->load(['photos', 'state', 'city', 'user']);
        Emails::businessApplied($shop);

        return response()->json([
            'data' => $this->present($shop),
            'message' => "Thanks! We'll review your business and email you, usually within 1–2 working days.",
        ], 201);
    }

    /** The business as its owner sees it, for other controllers (editing) to answer with. */
    public function presentForOwner(Shop $shop): array
    {
        return $this->present($shop);
    }

    private function present(Shop $shop): array
    {
        // Edits waiting for staff, and the last one they turned down (in the past month).
        $pending = $shop->status === ShopStatus::Active ? $shop->pendingChange : null;
        $turnedDown = $pending ? null : $shop->changes()
            ->where('status', \App\Models\ShopChange::REJECTED)
            ->where('reviewed_at', '>', now()->subDays(30))
            ->latest('reviewed_at')
            ->first();

        return [
            'pendingChanges' => $pending ? [
                'submittedAt' => $pending->submitted_at?->toIso8601String(),
                'items' => $pending->describe($shop),
            ] : null,
            'changesRejected' => $turnedDown ? [
                'reason' => $turnedDown->reason,
                'items' => collect($turnedDown->describe($shop))->pluck('label')->values(),
                'at' => $turnedDown->reviewed_at?->toIso8601String(),
            ] : null,
            'id' => $shop->id,
            'slug' => $shop->slug,
            'name' => $shop->name,
            'status' => $shop->status->value,
            'kind' => $shop->kind,
            'artisan' => $shop->artisanDetails(),
            'servicesStatus' => $shop->services_status,
            'servicesReason' => $shop->services_reason,
            'rejectionReason' => $shop->rejection_reason,
            'description' => $shop->description,
            'categories' => $shop->categories ?? [],
            'state' => $shop->state?->slug,
            'stateName' => $shop->state?->name,
            'city' => $shop->city?->name,
            'address' => $shop->address,
            'landmark' => $shop->landmark,
            'latitude' => $shop->latitude,
            'longitude' => $shop->longitude,
            'openingHours' => $shop->opening_hours,
            'cacNumber' => $shop->cac_number,
            'hasCacDocument' => (bool) $shop->cac_document_path,
            'cacVerified' => $shop->cac_verified_at !== null,
            'photos' => $shop->photos->map(fn ($p) => [
                'id' => $p->id,
                'url' => $p->url(),
                'isCover' => $p->is_cover,
                'isStorefront' => $p->is_storefront,
            ])->values(),
            'submittedAt' => $shop->submitted_at?->toIso8601String(),
            'approvedAt' => $shop->approved_at?->toIso8601String(),
            'subscriptionEndsAt' => $shop->subscription_ends_at?->toIso8601String(),
            'subscription' => BusinessSubscription::present($shop),
        ];
    }

    /**
     * An approved business adds services, so it's also found among artisans (a shoe shop that mends
     * shoes, a phone shop that repairs phones). Name, address and photos are already on file.
     */
    public function addServices(Request $request): JsonResponse
    {
        $me = $request->user();
        $shop = $me->shop()->with(['photos', 'state', 'city'])->first();
        abort_unless($shop && $shop->status === ShopStatus::Active, 409, 'Only approved business accounts can add services.');
        abort_if($shop->services_status === Shop::SERVICES_PENDING, 409, "We're already checking your services. We'll email you when it's done.");
        abort_if($shop->services_status === Shop::SERVICES_ACTIVE, 409, 'Your business already offers services.');

        $data = $request->validate([
            'trade' => ['required', 'string', Rule::in(Trades::slugs())],
            'extra_trades' => ['nullable', 'array', 'max:'.Trades::MAX_EXTRA],
            'extra_trades.*' => ['string', 'distinct', Rule::in(Trades::slugs())],
            'service_modes' => ['required', 'array', 'min:1'],
            'service_modes.*' => ['string', 'distinct', Rule::in(Trades::MODES)],
            'travel_km' => ['nullable', 'integer', 'between:1,100'],
            'years_experience' => ['nullable', 'integer', 'between:0,60'],
        ], [
            'trade.required' => 'Pick your main trade, e.g. Barber or Tailor.',
            'extra_trades.max' => 'You can add up to :max more trades.',
            'service_modes.required' => 'Choose how you work with customers.',
            'travel_km.between' => 'Choose how far you travel, between 1 and 100 km.',
        ]);

        $errors = [];
        if (in_array($data['trade'], $data['extra_trades'] ?? [], true)) {
            $errors['extra_trades'] = 'Your main trade is already included. Pick different ones.';
        }
        $home = in_array('home', $data['service_modes'], true);
        if ($home && empty($data['travel_km'])) {
            $errors['travel_km'] = 'Choose how far you can travel to customers.';
        }
        if ($errors) {
            return response()->json(['message' => reset($errors), 'errors' => array_map(fn ($e) => [$e], $errors)], 422);
        }

        $shop->forceFill([
            'trade' => $data['trade'],
            'extra_trades' => array_values($data['extra_trades'] ?? []),
            'service_modes' => array_values(array_intersect(Trades::MODES, $data['service_modes'])),
            'travel_km' => $home ? (int) $data['travel_km'] : null,
            'years_experience' => isset($data['years_experience']) ? (int) $data['years_experience'] : null,
            'services_status' => Shop::SERVICES_PENDING,
            'services_reason' => null,
            'services_submitted_at' => now(),
        ])->save();

        Emails::businessServicesRequested($shop->load('user'));

        return response()->json([
            'data' => $this->present($shop),
            'message' => "Thanks! We'll check your services and email you, usually within a working day. You can keep selling as normal.",
        ], 201);
    }

    /** The owner says they've paid to renew by bank transfer. An admin checks the bank and confirms. */
    public function requestRenewal(Request $request): JsonResponse
    {
        abort_unless(AppSettings::subscriptionsOn(), 404, 'Business accounts are free for now. There\'s nothing to renew.');
        $data = $request->validate([
            'payer_name' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:300'],
        ]);

        $shop = $request->user()->shop()->with(['photos', 'state', 'city'])->first();
        if (! $shop || $shop->status !== ShopStatus::Active) {
            abort(409, 'Only approved business accounts can be renewed.');
        }
        if ($shop->renewals()->where('status', ShopRenewal::REQUESTED)->exists()) {
            abort(409, "We're already checking your payment. We'll email you as soon as it's confirmed.");
        }

        $renewal = $shop->renewals()->create([
            'status' => ShopRenewal::REQUESTED,
            'amount_naira' => (int) AppSettings::get('business_fee_naira'),
            'months' => (int) AppSettings::get('business_period_months'),
            'payer_name' => isset($data['payer_name']) ? trim($data['payer_name']) : null,
            'note' => isset($data['note']) ? trim($data['note']) : null,
        ]);

        Emails::businessRenewalRequested($shop, $renewal);

        return response()->json([
            'data' => $this->present($shop->fresh(['photos', 'state', 'city'])),
            'message' => "Thanks! We'll confirm your payment and renew your business account, usually within a working day.",
        ], 201);
    }
}
