<?php

namespace App\Http\Controllers\Api;

use App\Enums\ShopStatus;
use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\ServicePackage;
use App\Models\Shop;
use App\Services\Bookings\BookingMoney;
use App\Support\AppSettings;
use App\Support\Emails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Packages: ready-made offers at a fixed price, for online work.
 *
 *   GET    /api/shops/{slug}/packages                 anyone
 *   GET    /api/me/packages                           the owner (with hidden ones)
 *   POST   /api/me/packages        { trade, title, description, includes[], price, delivery_days, revisions, active? }
 *   PATCH  /api/me/packages/{id}   same fields
 *   DELETE /api/me/packages/{id}
 *   POST   /api/me/packages/order  { ids[] }
 *   POST   /api/packages/{id}/buy  { note }           customer: makes a booking already quoted with the package's terms
 */
class PackageController extends Controller
{
    public function __construct(private BookingMoney $money, private BookingController $bookings) {}

    public function forShop(string $slug): JsonResponse
    {
        $shop = Shop::query()->live()->where('slug', $slug)->firstOrFail();

        return response()->json(['data' => $shop->sellsPackages()
            ? $shop->packages()->where('active', true)->get()->map(fn ($p) => $p->present())->values()
            : []]);
    }

    public function mine(Request $request): JsonResponse
    {
        $shop = $this->myShop($request);

        return response()->json([
            'data' => $shop->packages()->get()->map(fn ($p) => $p->present(owner: true))->values(),
            'max' => ServicePackage::MAX,
            'canSell' => $shop->sellsPackages(),
            'whyNot' => $shop->sellsPackages() ? null : ($shop->offersServices()
                ? 'Packages are for work you do online. Add "Online" to how you work in your services first.'
                : 'Offer services first. Once our team approves them, you can add packages.'),
            'trades' => collect(array_filter([$shop->trade, ...($shop->extra_trades ?? [])]))
                ->map(fn ($t) => ['slug' => $t, 'name' => \App\Support\Trades::find($t)['name'] ?? $t])->values(),
            'minPrice' => (int) AppSettings::get('booking_min_naira'),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $shop = $this->myShop($request);
        abort_unless($shop->sellsPackages(), 422, 'Packages are for work you do online, once your services are approved.');
        if ($shop->packages()->count() >= ServicePackage::MAX) {
            throw ValidationException::withMessages(['title' => 'You can have up to '.ServicePackage::MAX.' packages. Remove one to add another.']);
        }

        $package = new ServicePackage($this->validated($request, $shop) + ['sort_order' => (int) $shop->packages()->max('sort_order') + 1]);
        $package->shop_id = $shop->id;
        $package->save();

        return response()->json(['data' => $package->present(owner: true), 'message' => 'Package added. Customers can buy it from your page.'], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $shop = $this->myShop($request);
        $package = $shop->packages()->whereKey($id)->firstOrFail();
        $package->fill($this->validated($request, $shop))->save();

        return response()->json(['data' => $package->present(owner: true), 'message' => 'Saved. Orders already placed keep the old terms.']);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->myShop($request)->packages()->whereKey($id)->firstOrFail()->delete();

        return response()->json(['message' => 'Package removed.']);
    }

    public function order(Request $request): JsonResponse
    {
        $shop = $this->myShop($request);
        $ids = $request->validate(['ids' => ['required', 'array', 'max:'.ServicePackage::MAX], 'ids.*' => ['integer']])['ids'];
        DB::transaction(function () use ($shop, $ids) {
            foreach (array_values($ids) as $i => $id) {
                $shop->packages()->whereKey($id)->update(['sort_order' => $i]);
            }
        });

        return response()->json(['data' => $shop->packages()->get()->map(fn ($p) => $p->present(owner: true))->values()]);
    }

    /** Customer: buy a package. The booking starts quoted, with the package as the price and terms. */
    public function buy(Request $request, int $id): JsonResponse
    {
        $me = $request->user();
        abort_unless($me->isActive(), 403, 'Your account cannot do this right now. Please contact support.');

        $package = ServicePackage::query()->whereKey($id)->where('active', true)->with('shop.user')->firstOrFail();
        $shop = $package->shop;
        abort_unless($shop && $shop->status === ShopStatus::Active && $shop->sellsPackages(), 404, 'This package isn\'t available right now.');
        abort_if($shop->user_id === $me->id, 422, "You can't buy your own package.");
        abort_unless(\App\Support\BookingPay::open(), 422, "Paying for packages isn't open yet. Send them a request instead.");
        abort_unless($shop->user?->canReceivePayments(), 422, "{$shop->name} can't take payments right now. Send them a request instead.");

        $data = $request->validate([
            'note' => ['required', 'string', 'min:10', 'max:1500'],
        ], [
            'note.required' => 'Tell them what you need, e.g. your business name and colours.',
            'note.min' => 'Tell them a little more, so they can start straight away.',
        ]);

        $open = Booking::where('customer_id', $me->id)->where('shop_id', $shop->id)->whereIn('status', Booking::OPEN)->count();
        abort_if($open >= Booking::MAX_OPEN_PER_ARTISAN, 422, "You already have {$open} open orders with {$shop->name}. Finish or cancel one first.");

        $due = now('Africa/Lagos')->startOfDay()->addDays($package->delivery_days);

        $booking = DB::transaction(function () use ($me, $shop, $package, $data, $due) {
            $booking = new Booking([
                'customer_id' => $me->id,
                'shop_id' => $shop->id,
                'trade' => $package->trade,
                'mode' => 'online',
                'details' => [['key' => 'package', 'label' => 'Package', 'value' => $package->title]],
                'note' => trim($data['note']),
                'when_type' => 'date',
                'wanted_at' => $due->copy()->utc(),
            ]);
            $booking->service_package_id = $package->id;
            $booking->forceFill(['status' => Booking::ACCEPTED, 'responded_at' => now()])->save();

            // The package is the quote: price and terms, agreed when the customer pays.
            return $this->money->sendInvoice(
                $booking,
                $shop->user,
                [['label' => $package->title, 'amount' => $package->price_naira * 100]],
                null,
                [
                    'scope' => $package->description,
                    'deliverables' => array_values($package->includes ?? []),
                    'due_on' => $due->toDateString(),
                    'revisions' => $package->revisions,
                    'excluded' => null,
                    // Counted again from the day it's paid for.
                    'days' => $package->delivery_days,
                ],
                notify: false,
            );
        });

        Emails::packageOrdered($booking->fresh(['shop.user', 'customer']), $package);
        $fresh = $this->bookings->findFor($me, $booking->id);

        return response()->json([
            'data' => $this->bookings->present($fresh, $me),
            'message' => 'Order placed. Pay to start: '.$package->delivery_days.' day'.($package->delivery_days === 1 ? '' : 's').' from when you pay.',
        ], 201);
    }

    private function validated(Request $request, Shop $shop): array
    {
        $trades = array_values(array_filter([$shop->trade, ...($shop->extra_trades ?? [])]));
        $min = (int) AppSettings::get('booking_min_naira');

        $data = $request->validate([
            'trade' => ['required', 'string', Rule::in($trades)],
            'title' => ['required', 'string', 'min:3', 'max:80'],
            'description' => ['required', 'string', 'min:20', 'max:1200'],
            'includes' => ['required', 'array', 'min:1', 'max:'.ServicePackage::MAX_INCLUDES],
            'includes.*' => ['required', 'string', 'min:2', 'max:100'],
            'price' => ['required', 'integer', 'min:'.$min, 'max:50000000'],
            'delivery_days' => ['required', 'integer', 'min:1', 'max:'.ServicePackage::MAX_DAYS],
            'revisions' => ['required', 'integer', 'min:0', 'max:'.ServicePackage::MAX_REVISIONS],
            'active' => ['sometimes', 'boolean'],
        ], [
            'title.required' => 'Give the package a name, e.g. "Logo starter".',
            'description.min' => 'Describe what the customer gets in a sentence or two.',
            'includes.required' => 'List what\'s included, e.g. "2 logo ideas".',
            'price.min' => 'The smallest price is ₦'.number_format($min).'.',
            'price.integer' => 'Enter the price in whole naira, e.g. 25000.',
            'delivery_days.max' => 'Choose up to '.ServicePackage::MAX_DAYS.' days.',
        ]);

        return [
            'trade' => $data['trade'],
            'title' => trim($data['title']),
            'description' => trim($data['description']),
            'includes' => array_values(array_filter(array_map('trim', $data['includes']))),
            'price_naira' => (int) $data['price'],
            'delivery_days' => (int) $data['delivery_days'],
            'revisions' => (int) $data['revisions'],
            ...(array_key_exists('active', $data) ? ['active' => (bool) $data['active']] : []),
        ];
    }

    private function myShop(Request $request): Shop
    {
        $shop = Shop::query()->where('user_id', $request->user()->id)->first();
        abort_unless($shop && $shop->status !== ShopStatus::Suspended && $shop->status !== ShopStatus::Rejected, 404, 'Set up your business page first.');

        return $shop;
    }
}
