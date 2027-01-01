<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every movement of money Rezlify knows about, read from the tables that already record it. Amounts are kobo.
 *
 *   sale    a customer paid a person through Rezlify   (gross = paid, owner = the person's share)
 *   charge  a person paid Rezlify for something        (gross = paid)
 *   payout  Rezlify sent money to a person's bank      (gross = sent)
 *   refund  money given back to a customer             (gross = returned)
 */
class MoneyLedger
{
    public const KINDS = ['sale', 'charge', 'payout', 'refund'];

    public const SOURCES = ['website', 'book', 'event', 'marketplace', 'booking', 'publishing', 'photos', 'website_fee', 'business', 'lawyer', 'ai', 'flyer'];

    /** What shows in Studio. The marketplace and bookings have their own pages. */
    public const STUDIO_SOURCES = ['website', 'book', 'event', 'publishing', 'photos', 'website_fee', 'ai', 'flyer'];

    public static function query(): Builder
    {
        $parts = [];
        foreach (self::parts() as [$tables, $sql]) {
            foreach ($tables as $table) {
                if (! Schema::hasTable($table)) {
                    continue 2;
                }
            }
            $parts[] = $sql;
        }
        if ($parts === []) {
            $parts[] = self::row('website', 'sale', "''", "''", "''", "''", '0', '0', '0', '0', "''", 'CURRENT_TIMESTAMP', 'users WHERE 1 = 0');
        }

        return DB::query()->fromRaw('('.implode(' UNION ALL ', $parts).') as m');
    }

    /** Adds the filters both pages share. Dates are days in Nigeria. */
    public static function filter(Builder $query, array $filters): Builder
    {
        if (in_array($filters['kind'] ?? null, self::KINDS, true)) {
            $query->where('m.kind', $filters['kind']);
        }
        if (in_array($filters['source'] ?? null, self::SOURCES, true)) {
            $query->where('m.source', $filters['source']);
        }
        if (($from = self::day($filters['from'] ?? null)) !== null) {
            $query->where('m.happened_at', '>=', $from->utc()->format('Y-m-d H:i:s'));
        }
        if (($to = self::day($filters['to'] ?? null)) !== null) {
            $query->where('m.happened_at', '<', $to->addDay()->utc()->format('Y-m-d H:i:s'));
        }

        return $query;
    }

    public static function like(mixed $search): ?string
    {
        $term = is_string($search) ? trim(mb_substr($search, 0, 80)) : '';

        return $term === '' ? null : '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($term)).'%';
    }

    public static function iso(?string $value): ?string
    {
        return $value ? Carbon::parse($value, 'UTC')->toIso8601String() : null;
    }

    private static function day(mixed $value): ?Carbon
    {
        if (! is_string($value) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return Carbon::createFromFormat('!Y-m-d', $value, 'Africa/Lagos');
    }

    private static function row(string $source, string $kind, string $owner, string $title, string $party, string $reference, string $gross, string $rezlify, string $providerFee, string $share, string $status, string $at, string $from): string
    {
        return "SELECT '{$source}' AS source, '{$kind}' AS kind, {$owner} AS owner_id, {$title} AS title, {$party} AS party, {$reference} AS reference, "
            ."{$gross} AS gross, {$rezlify} AS rezlify, {$providerFee} AS provider_fee, {$share} AS share, {$status} AS status, {$at} AS happened_at FROM {$from}";
    }

    private static function payout(string $source, string $alias, string $title, string $from): string
    {
        return self::row($source, 'payout', "{$alias}.user_id", $title, "''", "''", "{$alias}.amount", '0', '0', "{$alias}.amount",
            "CASE {$alias}.status WHEN 'successful' THEN 'sent' WHEN 'failed' THEN 'failed' ELSE 'sending' END",
            "COALESCE({$alias}.sent_at, {$alias}.created_at)", $from);
    }

    /** Publishing a book and buying photo space: a person paying Rezlify through Paystack. */
    private static function purchase(string $source, string $title, string $from): string
    {
        return self::row($source, 'charge', 'p.user_id', $title, "''", "COALESCE(p.reference, '')", 'p.amount', 'p.amount - p.fees', 'p.fees', '0',
            "CASE p.status WHEN 'paid' THEN 'paid' ELSE 'pending' END", 'COALESCE(p.paid_at, p.created_at)', $from);
    }

    /** A bank transfer a member of staff confirms. These tables keep naira, not kobo. */
    private static function transfer(string $source, string $owner, string $title, string $status, string $from): string
    {
        return self::row($source, 'charge', $owner, $title, "COALESCE(t.payer_name, '')", "''", 't.amount_naira * 100', 't.amount_naira * 100', '0', '0',
            $status, 'COALESCE(t.decided_at, t.created_at)', $from);
    }

    private static function parts(): array
    {
        $siteOrders = 'site_orders o JOIN sites s ON s.id = o.site_id';
        $siteStatus = "CASE o.payment_status WHEN 'paid' THEN 'paid' WHEN 'refund_due' THEN 'refund_due' WHEN 'refunded' THEN 'refunded' ELSE 'pending' END";
        $books = 'book_sales b JOIN sermon_books sb ON sb.id = b.sermon_book_id';
        $events = 'event_orders e JOIN event_pages p ON p.id = e.event_page_id';
        $market = 'orders o JOIN listings l ON l.id = o.listing_id JOIN users u ON u.id = o.buyer_id';
        $bookings = 'bookings k JOIN shops h ON h.id = k.shop_id JOIN users u ON u.id = k.customer_id';

        return [
            [['site_orders', 'sites'], self::row('website', 'sale', 's.user_id', "'Order ' || o.code", 'o.customer_name', "COALESCE(o.payment_reference, '')",
                'COALESCE(o.amount_paid, 0)', 'COALESCE(o.rezlify_fee, 0)', 'COALESCE(o.provider_fee, 0)', 'COALESCE(o.owner_amount, 0)', $siteStatus,
                'COALESCE(o.paid_at, o.created_at)', "{$siteOrders} WHERE o.payment_status <> 'unpaid'")],
            [['site_orders', 'sites'], self::row('website', 'refund', 's.user_id', "'Order ' || o.code", 'o.customer_name', "COALESCE(o.payment_reference, '')",
                'COALESCE(o.amount_paid, 0)', '0', '0', '0', "'refunded'", 'o.refunded_at', "{$siteOrders} WHERE o.refunded_at IS NOT NULL")],
            [['site_order_payouts', 'site_orders'], self::payout('website', 'x', "'Order ' || o.code", 'site_order_payouts x JOIN site_orders o ON o.id = x.site_order_id')],

            [['book_sales', 'sermon_books'], self::row('book', 'sale', 'b.user_id', "COALESCE(sb.title, 'Book')", "COALESCE(b.buyer_name, b.buyer_email)", 'b.reference',
                'b.amount', 'COALESCE(b.rezlify_fee, 0)', 'COALESCE(b.provider_fee, 0)', 'COALESCE(b.author_amount, 0)',
                "CASE WHEN b.refunded_at IS NOT NULL THEN 'refunded' WHEN b.status = 'paid' THEN 'paid' WHEN b.status = 'failed' THEN 'failed' ELSE 'pending' END",
                'COALESCE(b.paid_at, b.created_at)', $books)],
            [['book_sales', 'sermon_books'], self::row('book', 'refund', 'b.user_id', "COALESCE(sb.title, 'Book')", "COALESCE(b.buyer_name, b.buyer_email)", 'b.reference',
                'b.amount', '0', '0', '0', "'refunded'", 'b.refunded_at', "{$books} WHERE b.refunded_at IS NOT NULL")],
            [['book_sale_payouts', 'book_sales', 'sermon_books'], self::payout('book', 'x', "COALESCE(sb.title, 'Book')",
                'book_sale_payouts x JOIN book_sales b ON b.id = x.book_sale_id JOIN sermon_books sb ON sb.id = b.sermon_book_id')],

            [['event_orders', 'event_pages'], self::row('event', 'sale', 'p.user_id', 'p.title', 'e.name', 'e.reference',
                'e.amount', 'e.rezlify_fee', 'e.provider_fee', 'e.organiser_amount',
                "CASE WHEN e.refunded_at IS NOT NULL THEN 'refunded' WHEN e.status = 'paid' THEN 'paid' WHEN e.status = 'refund_due' THEN 'refund_due' ELSE 'pending' END",
                'COALESCE(e.paid_at, e.created_at)', $events)],
            [['event_orders', 'event_pages'], self::row('event', 'refund', 'p.user_id', 'p.title', 'e.name', 'e.reference',
                'e.amount', '0', '0', '0', "'refunded'", 'e.refunded_at', "{$events} WHERE e.refunded_at IS NOT NULL")],
            [['event_payouts', 'event_pages'], self::payout('event', 'x', 'p.title', 'event_payouts x JOIN event_pages p ON p.id = x.event_page_id')],

            [['orders', 'listings'], self::row('marketplace', 'sale', 'o.seller_id', 'l.title', 'u.name', 'o.reference',
                'o.item_amount', 'o.fee_amount', 'o.processor_fee', 'o.seller_amount',
                "CASE WHEN o.refunded_at IS NOT NULL THEN 'refunded' ELSE 'paid' END", 'o.paid_at', "{$market} WHERE o.paid_at IS NOT NULL")],
            [['orders', 'listings'], self::row('marketplace', 'refund', 'o.seller_id', 'l.title', 'u.name', 'o.reference',
                'o.item_amount', '0', '0', '0', "'refunded'", 'o.refunded_at', "{$market} WHERE o.refunded_at IS NOT NULL")],
            [['payouts', 'orders', 'listings'], self::payout('marketplace', 'x', 'l.title', 'payouts x JOIN orders o ON o.id = x.order_id JOIN listings l ON l.id = o.listing_id')],

            [['bookings', 'shops'], self::row('booking', 'sale', 'h.user_id', "'Booking ' || k.reference", 'u.name', 'k.reference',
                'COALESCE(k.charge_amount, 0)', 'COALESCE(k.fee_amount, 0)', 'k.processor_fee', 'COALESCE(k.artisan_amount, 0)',
                "CASE k.status WHEN 'refunded' THEN 'refunded' ELSE 'paid' END", 'k.paid_at', "{$bookings} WHERE k.paid_at IS NOT NULL")],
            [['booking_payouts', 'bookings'], self::payout('booking', 'x', "'Booking ' || k.reference", 'booking_payouts x JOIN bookings k ON k.id = x.booking_id')],

            [['sermon_book_purchases', 'sermon_books'], self::purchase('publishing', "COALESCE(sb.title, 'Book publishing')",
                'sermon_book_purchases p LEFT JOIN sermon_books sb ON sb.id = p.sermon_book_id')],
            [['flyer_mark_payments'], self::purchase('flyer', "'Rezlify mark removed: ' || p.title", 'flyer_mark_payments p')],
            [['property_fee_payments'], self::purchase('publishing', "'Property posting: ' || p.title", 'property_fee_payments p')],
            [['sponsor_payments'], self::purchase('publishing', "'Sponsored ad: ' || p.title", 'sponsor_payments p WHERE p.amount > 0')],
            [['ai_top_ups'], self::purchase('ai', "CASE WHEN p.feature = 'rezai' THEN 'Rezlify AI credits' ELSE 'Extra AI tries' END", 'ai_top_ups p')],
            [['site_gallery_purchases'], self::purchase('photos', "'Photo gallery: ' || p.photos || ' photos'", 'site_gallery_purchases p')],
            [['site_payments', 'sites'], self::transfer('website_fee', 's.user_id', "'Website: ' || COALESCE(s.name, 'your website')",
                "'paid'", 'site_payments t JOIN sites s ON s.id = t.site_id')],
            [['shop_renewals', 'shops'], self::transfer('business', 'h.user_id', "'Business account'",
                "CASE t.status WHEN 'confirmed' THEN 'paid' WHEN 'declined' THEN 'failed' ELSE 'pending' END", 'shop_renewals t JOIN shops h ON h.id = t.shop_id')],
            [['lawyer_payments', 'lawyer_profiles', 'shops'], self::transfer('lawyer', 'h.user_id', "'Lawyer listing'",
                "CASE t.status WHEN 'confirmed' THEN 'paid' WHEN 'declined' THEN 'failed' ELSE 'pending' END",
                'lawyer_payments t JOIN lawyer_profiles w ON w.id = t.lawyer_profile_id JOIN shops h ON h.id = w.shop_id')],
        ];
    }
}
