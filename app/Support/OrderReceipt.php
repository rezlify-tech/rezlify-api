<?php

namespace App\Support;

use App\Enums\DeliveryMethod;
use App\Enums\OrderStatus;
use App\Enums\ShopStatus;
use App\Models\Order;

/**
 * The pieces of a Buy now receipt that both the private receipt and the public check share.
 * Load with: listing.shop, listing.city, listing.state, buyer, seller.
 */
class OrderReceipt
{
    /** The business name if the item was sold from a live business page, otherwise the seller's name. */
    public static function sellerName(Order $order): ?string
    {
        $shop = $order->listing?->shop;

        return $shop && $shop->status === ShopStatus::Active ? $shop->name : $order->seller?->name;
    }

    /** The live business page's slug, for a link. */
    public static function shopSlug(Order $order): ?string
    {
        $shop = $order->listing?->shop;

        return $shop && $shop->status === ShopStatus::Active ? $shop->slug : null;
    }

    public static function place(Order $order): string
    {
        return trim(($order->listing?->city?->name ?? '').', '.($order->listing?->state?->name ?? ''), ', ');
    }

    public static function delivery(Order $order): string
    {
        return match ($order->delivery_method) {
            DeliveryMethod::Meetup => 'Met in person',
            DeliveryMethod::SellerDelivery => 'Seller delivered',
        };
    }

    /** Whole naira refunded, or null. A Buy now refund is always the full amount. */
    public static function refunded(Order $order): ?int
    {
        return $order->status === OrderStatus::Refunded ? intdiv($order->item_amount, 100) : null;
    }

    /** "Adaeze Okafor" → "Adaeze O.", for the public check. */
    public static function shortName(?string $name): ?string
    {
        $parts = preg_split('/\s+/', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY);
        if (! $parts) {
            return null;
        }
        $first = array_shift($parts);
        $last = $parts ? mb_strtoupper(mb_substr(end($parts), 0, 1)).'.' : '';

        return trim("{$first} {$last}");
    }
}
