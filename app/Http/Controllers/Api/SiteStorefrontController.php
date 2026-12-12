<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\SiteBasket;
use App\Models\SiteOrder;
use App\Models\SiteProduct;
use App\Services\Payments\Paystack;
use App\Services\Payments\PaymentUnavailable;
use App\Services\Payments\SiteOrderPayments;
use App\Support\ClientIp;
use App\Support\Emails;
use App\Support\Phone;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * What a visitor to a published business website can do. No account is needed; money is in kobo.
 *
 *   GET    /api/sites/{name}/products
 *   GET    /api/sites/{name}/products/{slug}
 *   GET    /api/sites/{name}/basket                       header X-Basket-Token
 *   POST   /api/sites/{name}/basket/items   { product_id, variant_id?, quantity }   starts a basket if there is none;
 *                                           the reply has the token to keep (send it back as X-Basket-Token)
 *   PATCH  /api/sites/{name}/basket/items/{id}   { quantity }   (0 removes the line)
 *   DELETE /api/sites/{name}/basket/items/{id}
 *   POST   /api/sites/{name}/checkout       { customer_name, phone, email?, delivery_method: pickup|delivery, address?, note? }   header X-Basket-Token
 *   GET    /api/sites/{name}/orders/{code}?phone=   the customer checks on an order with the code and their phone number
 *
 * Products are live (current price and stock), not part of the published snapshot.
 */
class SiteStorefrontController extends Controller
{
    public const TOKEN_HEADER = 'X-Basket-Token';

    /** GET /api/sites/{name}/products : see App\Support\SiteProductSlice for the parameters. */
    public function products(Request $request, string $name): JsonResponse
    {
        return response()->json(\App\Support\SiteProductSlice::run($this->publishedSite($name), $request))->header('Cache-Control', 'public, max-age=30');
    }

    public function product(string $name, string $slug): JsonResponse
    {
        $site = $this->publishedSite($name);
        $product = $site->products()->where('is_visible', true)->where('slug', $slug)->firstOrFail();

        return response()->json(['data' => $product->present()]);
    }

    public function basket(Request $request, string $name): JsonResponse
    {
        $site = $this->publishedSite($name);
        $basket = SiteBasket::findFor($site, $request->header(self::TOKEN_HEADER));

        return response()->json(['data' => $basket ? $basket->summary() : ['lines' => [], 'count' => 0, 'subtotal' => 0, 'kitchen' => \App\Support\SiteKitchen::status($site)]]);
    }

    public function addItem(Request $request, string $name): JsonResponse
    {
        $site = $this->publishedSite($name);
        $data = $request->validate([
            'product_id' => ['required', 'integer'],
            'variant_id' => ['nullable', 'integer'],
            'choices' => ['nullable', 'array', 'max:40'],
            'choices.*' => ['integer'],
            'note' => ['nullable', 'string', 'max:200'],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:100000'],
        ]);

        $product = $site->products()->where('is_visible', true)->whereKey($data['product_id'])->first();
        if (! $product) {
            throw ValidationException::withMessages(['product_id' => 'This item is not available.']);
        }
        $variant = isset($data['variant_id']) ? $product->variants()->whereKey($data['variant_id'])->first() : null;
        if (isset($data['variant_id']) && ! $variant) {
            throw ValidationException::withMessages(['variant_id' => 'That choice is not available.']);
        }

        $basket = SiteBasket::findFor($site, $request->header(self::TOKEN_HEADER)) ?? SiteBasket::startFor($site);

        try {
            $basket->add($product, (float) $data['quantity'], $variant, $data['choices'] ?? [], $data['note'] ?? null);
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['quantity' => $e->getMessage()]);
        }

        return response()->json(['data' => $basket->summary(), 'token' => $basket->token], 201);
    }

    public function setItem(Request $request, string $name, int $id): JsonResponse
    {
        $site = $this->publishedSite($name);
        $basket = $this->myBasket($request, $site);
        $line = $basket->items()->whereKey($id)->firstOrFail();
        $data = $request->validate(['quantity' => ['required', 'numeric', 'min:0', 'max:100000']]);

        try {
            $basket->setQuantity($line, (float) $data['quantity']);
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['quantity' => $e->getMessage()]);
        }

        return response()->json(['data' => $basket->summary()]);
    }

    public function removeItem(Request $request, string $name, int $id): JsonResponse
    {
        $site = $this->publishedSite($name);
        $basket = $this->myBasket($request, $site);
        $basket->items()->whereKey($id)->firstOrFail()->delete();

        return response()->json(['data' => $basket->summary()]);
    }

    public const ORDERS_PER_SENDER_PER_DAY = 10;

    public function checkout(Request $request, string $name): JsonResponse
    {
        $site = $this->publishedSite($name);

        $data = $request->validate([
            'customer_name' => ['required', 'string', 'max:80'],
            'phone' => ['required', 'string', 'max:20'],
            // Paystack needs an email for the receipt.
            'email' => [Rule::requiredIf(Paystack::siteCanTakePayments($site)), 'nullable', 'email', 'max:160'],
            'delivery_method' => ['required', Rule::in(['pickup', 'delivery'])],
            'address' => ['nullable', 'required_if:delivery_method,delivery', 'string', 'max:300'],
            'delivery_area' => ['nullable', 'string', 'max:80'],
            'note' => ['nullable', 'string', 'max:500'],
            'needed_on' => ['nullable', 'string', 'max:10'],
            'delivery_slot' => ['nullable', Rule::in(\App\Support\SiteDeliverySlots::KEYS)],
            'website' => ['nullable', 'string'],
        ], [
            'address.required_if' => 'Tell us where to deliver it.',
            'email.required' => 'Enter your email. Your payment receipt is sent there.',
        ]);

        $phone = Phone::normalize($data['phone']);
        if (! $phone) {
            throw ValidationException::withMessages(['phone' => 'Enter a Nigerian mobile number, like 0803 123 4567.']);
        }

        // Bots fill the hidden "website" field: accept quietly, keep nothing.
        if (! empty($data['website'])) {
            return response()->json(['message' => 'Order received.'], 201);
        }

        $ipHash = hash('sha256', ClientIp::from($request).'|'.config('app.key'));
        $today = SiteOrder::query()->where('site_id', $site->id)->where('ip_hash', $ipHash)->where('created_at', '>=', now()->subDay())->count();
        abort_if($today >= self::ORDERS_PER_SENDER_PER_DAY, 429, 'You\'ve placed a few orders already today. The business will be in touch.');

        $basket = SiteBasket::findFor($site, $request->header(self::TOKEN_HEADER));
        if (! $basket) {
            throw ValidationException::withMessages(['basket' => 'Your basket is empty.']);
        }

        // Closed, paused, or under the minimum: the basket is kept, and the customer is told why.
        try {
            \App\Support\SiteKitchen::assertCanOrder($site, (int) $basket->summary()['subtotal']);
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['basket' => $e->getMessage()]);
        }

        // Made-to-order items need notice, so the date can't be sooner than the longest one.
        $lead = \App\Support\SiteLeadTime::forBasket($basket);
        try {
            $neededOn = \App\Support\SiteLeadTime::check($data['needed_on'] ?? null, $lead['days'], $lead['names']);
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['needed_on' => $e->getMessage()]);
        }

        // The fee is worked out here from the owner's rules, never taken from the browser.
        $quote = ['fee' => 0, 'area' => null, 'online' => false, 'eta' => null];
        if ($data['delivery_method'] === 'delivery') {
            try {
                $quote = \App\Support\SiteDelivery::quote($site, $data['delivery_area'] ?? null);
            } catch (DomainException $e) {
                throw ValidationException::withMessages(['delivery_area' => $e->getMessage()]);
            }
        }

        try {
            $order = SiteOrder::placeFrom($basket, [
                'customer_name' => trim($data['customer_name']),
                'phone' => $phone,
                'email' => $data['email'] ?? null,
                'delivery_method' => $data['delivery_method'],
                'address' => $data['delivery_method'] === 'delivery' ? trim((string) $data['address']) : null,
                'note' => isset($data['note']) ? trim($data['note']) : null,
                'delivery_fee' => $quote['fee'],
                'delivery_area' => $quote['area'],
                'delivery_fee_online' => $quote['online'],
                'delivery_eta' => $quote['eta'],
                'needed_on' => $neededOn,
                'delivery_slot' => $data['delivery_method'] === 'delivery' ? ($data['delivery_slot'] ?? null) : null,
            ], $ipHash);
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['basket' => $e->getMessage()]);
        }

        // Pay online: the order waits for payment, and the customer goes to Paystack to pay.
        if (Paystack::siteCanTakePayments($site)) {
            $order->startOnlinePayment();
            try {
                $start = app(Paystack::class)->initialize($order->payment_reference, $order->chargeable(), (string) $order->email, $site->publicUrl('/shop/order?code='.$order->code), ['order_id' => $order->id, 'site' => $site->name, 'code' => $order->code]);
            } catch (PaymentUnavailable $e) {
                report($e);
                $order->expireUnpaid();
                throw ValidationException::withMessages(['payment' => 'We could not start your payment. Please try again in a moment.']);
            }

            return response()->json(['data' => $order->fresh('items')->present(), 'payment' => ['url' => $start['url']], 'message' => 'Taking you to pay…'], 201);
        }

        Emails::siteOrderPlaced($order);

        return response()->json(['data' => $order->present(), 'message' => 'Order received. '.$site->title.' will confirm it with you.'], 201);
    }

    public function order(Request $request, string $name, string $code): JsonResponse
    {
        $site = $this->publishedSite($name);
        $phone = Phone::normalize((string) $request->query('phone'));
        $order = $phone ? $site->orders()->where('code', strtoupper($code))->where('phone', $phone)->with('items')->first() : null;

        // The same answer for a wrong code and a wrong number, so codes can't be guessed.
        abort_unless($order, 404, 'We couldn\'t find that order. Check the code and the phone number you used.');

        // Back from Paystack before its notification arrived: ask it directly.
        $order = app(SiteOrderPayments::class)->sync($order);

        return response()->json(['data' => $order->present()]);
    }

    private function myBasket(Request $request, Site $site): SiteBasket
    {
        $basket = SiteBasket::findFor($site, $request->header(self::TOKEN_HEADER));
        abort_unless($basket, 404, 'Your basket has expired. Add the item again.');

        return $basket;
    }

    private function publishedSite(string $name): Site
    {
        return Site::query()->where('name', $name)->whereNotNull('published')->whereNull('suspended_at')->firstOrFail();
    }
}
