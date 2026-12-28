<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\ListingStatus;
use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\IdentityVerification;
use App\Models\LedgerEntry;
use App\Models\Listing;
use App\Models\Order;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * GET /api/admin/stats?period=today|week|month
 *
 * The admin home's numbers: each one for the period and the period before, plus the last 30 days
 * day by day (Lagos time). Only the numbers for areas the staff member's role covers.
 * Amounts in naira.
 */
class StatsController extends Controller
{
    private const DAYS = 30;

    public function __invoke(Request $request): JsonResponse
    {
        $period = in_array($request->query('period'), ['today', 'week', 'month'], true) ? $request->query('period') : 'week';
        $me = $request->user();
        $any = fn (string ...$p) => collect($p)->contains(fn ($x) => $me->hasPermission($x));

        $now = CarbonImmutable::now('Africa/Lagos');
        [$from, $prevFrom, $prevTo] = match ($period) {
            'today' => [$now->startOfDay(), $now->startOfDay()->subDay(), $now->subDay()],
            'month' => [$now->subDays(30), $now->subDays(60), $now->subDays(30)],
            default => [$now->subDays(7), $now->subDays(14), $now->subDays(7)],
        };
        // Enough history for the period before and for the 30-day chart.
        $since = min($prevFrom, $now->startOfDay()->subDays(self::DAYS - 1))->utc();

        // [key, label, unit, permission check, rows of [time, amount]]
        $defs = [
            ['signups', 'New accounts', 'count', $any('users.view'),
                fn () => User::query()->where('created_at', '>=', $since)->pluck('created_at')->map(fn ($t) => [$t, 1])],
            ['verified', 'Verified to get paid', 'count', $any('users.view', 'verifications.review'),
                fn () => IdentityVerification::query()->where('status', 'approved')->where('verified_at', '>=', $since)->pluck('verified_at')->map(fn ($t) => [$t, 1])],
            ['ads', 'New ads', 'count', $any('ads.review'),
                fn () => Listing::query()->whereNotNull('published_at')->where('published_at', '>=', $since)->pluck('published_at')->map(fn ($t) => [$t, 1])],
            ['orders', 'Buy now orders paid', 'count', $any('orders.disputes', 'money.confirm'),
                fn () => Order::query()->whereNotNull('paid_at')->where('paid_at', '>=', $since)->pluck('paid_at')->map(fn ($t) => [$t, 1])],
            ['ordersValue', 'Buy now sales', 'naira', $any('orders.disputes', 'money.confirm'),
                fn () => Order::query()->whereNotNull('paid_at')->where('paid_at', '>=', $since)->get(['paid_at', 'item_amount'])->map(fn ($o) => [$o->paid_at, intdiv((int) $o->item_amount, 100)])],
            ['bookings', 'Jobs paid', 'count', $any('bookings.disputes', 'money.confirm'),
                fn () => Booking::query()->whereNotNull('paid_at')->where('paid_at', '>=', $since)->pluck('paid_at')->map(fn ($t) => [$t, 1])],
            ['bookingsValue', 'Job value', 'naira', $any('bookings.disputes', 'money.confirm'),
                fn () => Booking::query()->whereNotNull('paid_at')->where('paid_at', '>=', $since)->get(['paid_at', 'invoice_total'])->map(fn ($b) => [$b->paid_at, intdiv((int) $b->invoice_total, 100)])],
            ['income', 'Rezlify fees earned', 'naira', $any('money.confirm', 'settings.manage'),
                fn () => LedgerEntry::query()->where('account', 'platform_fees')->where('direction', 'credit')->where('created_at', '>=', $since)->get(['created_at', 'amount'])->map(fn ($e) => [$e->created_at, intdiv((int) $e->amount, 100)])],
        ];

        // Money received through Rezlify's own payment pages. Amounts are kept in kobo, shown in naira.
        $money = $any('money.confirm', 'settings.manage');
        $takings = fn (string $model, string $col = 'amount', bool $skipRefunded = false) => fn () => $model::query()
            ->whereNotNull('paid_at')->where('paid_at', '>=', $since)
            ->when($skipRefunded, fn ($q) => $q->whereNull('refunded_at'))
            ->get(['paid_at', $col])
            ->map(fn ($r) => [$r->paid_at, intdiv((int) $r->{$col}, 100)]);
        $bookPublish = $takings(\App\Models\SermonBookPurchase::class);
        $bookFees = $takings(\App\Models\BookSale::class, 'rezlify_fee', true);
        $sitePublish = $takings(\App\Models\SitePublishPayment::class);
        $packs = $takings(\App\Models\SiteGalleryPurchase::class);
        $aiTries = $takings(\App\Models\AiTopUp::class);
        $markSales = $takings(\App\Models\FlyerMarkPayment::class);
        $defs = array_merge($defs, [
            ['earned', 'Rezlify earnings from publishing, packs and book sales', 'naira', $money,
                fn () => $bookPublish()->concat($bookFees())->concat($sitePublish())->concat($packs())->concat($aiTries())->concat($markSales())->concat($takings(\App\Models\PropertyFeePayment::class)())->concat($takings(\App\Models\SponsorPayment::class)())],
            ['bookPublishing', 'Book publishing payments', 'naira', $money, $bookPublish],
            ['bookSales', 'Book sales (paid by readers)', 'naira', $money, $takings(\App\Models\BookSale::class, 'amount', true)],
            ['bookSaleFees', 'Rezlify fees from book sales', 'naira', $money, $bookFees],
            ['websitePublishing', 'Website publishing payments', 'naira', $money, $sitePublish],
            ['galleryPacks', 'Client project pack payments', 'naira', $money, $packs],
            ['aiTopUps', 'Extra AI tries sold', 'naira', $money, $aiTries],
            ['sponsoredAds', 'Sponsored ads sold', 'naira', $money, fn () => $takings(\App\Models\SponsorPayment::class)()->filter(fn ($row) => $row[1] > 0)->values()],
            ['flyerMarks', 'Rezlify mark removals sold', 'naira', $money, $markSales],
        ]);

        // Events, forms and flyers.
        $pages = $any('users.view', 'ads.review', 'settings.manage');
        $cash = $any('money.confirm', 'settings.manage');
        $made = fn (string $kind) => fn () => \App\Models\EventPage::query()->where('kind', $kind)->where('created_at', '>=', $since)
            ->pluck('created_at')->map(fn ($t) => [$t, 1]);
        $joined = fn (string $kind) => fn () => \App\Models\EventRegistration::query()->where('created_at', '>=', $since)
            ->whereHas('event', fn ($q) => $q->where('kind', $kind))->pluck('created_at')->map(fn ($t) => [$t, 1]);
        $sales = fn () => \App\Models\EventOrder::query()->where('status', \App\Models\EventOrder::PAID)->where('paid_at', '>=', $since);
        $eventFees = fn () => $sales()->get(['paid_at', 'rezlify_fee'])->map(fn ($o) => [$o->paid_at, intdiv((int) $o->rezlify_fee, 100)]);
        // The overall earnings card counts event commission too.
        foreach ($defs as $i => $d) {
            if ($d[0] === 'earned') {
                $base = $d[4];
                $defs[$i][1] = 'Rezlify earnings from publishing, packs, book sales, events and forms';
                $defs[$i][4] = fn () => $base()->concat($eventFees());
            }
        }
        $defs = array_merge($defs, [
            ['newEvents', 'New events', 'count', $pages, $made('event')],
            ['newForms', 'New forms', 'count', $pages, $made('form')],
            ['newFlyers', 'New "I Will Attend" flyers', 'count', $pages, $made('flyer')],
            ['eventRegistrations', 'Event registrations', 'count', $pages, $joined('event')],
            ['formResponses', 'Form responses', 'count', $pages, $joined('form')],
            ['eventPayments', 'Ticket and form payments', 'count', $cash, fn () => $sales()->pluck('paid_at')->map(fn ($t) => [$t, 1])],
            ['eventSales', 'Ticket and form sales', 'naira', $cash, fn () => $sales()->get(['paid_at', 'amount'])->map(fn ($o) => [$o->paid_at, intdiv((int) $o->amount, 100)])],
            ['eventFees', 'Rezlify fees from tickets and forms', 'naira', $cash, $eventFees],
        ]);

        $days = collect(range(self::DAYS - 1, 0))->map(fn ($n) => $now->startOfDay()->subDays($n)->format('Y-m-d'));
        $metrics = [];
        foreach ($defs as [$key, $label, $unit, $allowed, $rows]) {
            if (! $allowed) {
                continue;
            }
            /** @var Collection<int, array{0: \DateTimeInterface, 1: int}> $rows */
            $rows = $rows()->map(fn ($r) => [CarbonImmutable::parse($r[0])->setTimezone('Africa/Lagos'), $r[1]]);
            $byDay = $rows->groupBy(fn ($r) => $r[0]->format('Y-m-d'))->map(fn ($g) => $g->sum(fn ($r) => $r[1]));

            $metrics[] = [
                'key' => $key,
                'label' => $label,
                'unit' => $unit,
                'value' => $rows->filter(fn ($r) => $r[0] >= $from)->sum(fn ($r) => $r[1]),
                'previous' => $rows->filter(fn ($r) => $r[0] >= $prevFrom && $r[0] < $prevTo)->sum(fn ($r) => $r[1]),
                'series' => $days->map(fn ($d) => ['date' => $d, 'value' => (int) ($byDay[$d] ?? 0)])->values(),
            ];
        }

        // Right now (not per period).
        $current = [];
        if ($any('ads.review')) {
            $current[] = ['key' => 'liveAds', 'label' => 'Live ads', 'unit' => 'count', 'value' => Listing::where('status', ListingStatus::Active)->count()];
        }
        if ($any('users.view')) {
            $current[] = ['key' => 'accounts', 'label' => 'Accounts', 'unit' => 'count', 'value' => User::count()];
        }
        if ($any('money.confirm', 'orders.disputes', 'bookings.disputes')) {
            $current[] = ['key' => 'held', 'label' => 'Money held for buyers and customers', 'unit' => 'naira', 'value' => intdiv(LedgerEntry::balance('escrow'), 100)];
        }

        if ($money) {
            $all = fn (string $model, string $col = 'amount') => (int) $model::query()->whereNotNull('paid_at')->sum($col);
            $current[] = ['key' => 'earnedAll', 'label' => 'Earned to date (publishing, packs, book fees)', 'unit' => 'naira', 'value' => intdiv(
                $all(\App\Models\SermonBookPurchase::class)
                + $all(\App\Models\SitePublishPayment::class)
                + $all(\App\Models\SiteGalleryPurchase::class)
                + $all(\App\Models\AiTopUp::class)
                + $all(\App\Models\FlyerMarkPayment::class)
                + $all(\App\Models\PropertyFeePayment::class)
                + $all(\App\Models\SponsorPayment::class)
                + (int) \App\Models\BookSale::query()->whereNotNull('paid_at')->whereNull('refunded_at')->sum('rezlify_fee'),
                100,
            )];
        }

        if ($pages) {
            $current[] = ['key' => 'openPages', 'label' => 'Events, forms and flyers open', 'unit' => 'count', 'value' => \App\Models\EventPage::query()->where('status', 'open')->count()];
            $current[] = ['key' => 'flyersMade', 'label' => 'Attending flyers saved or shared', 'unit' => 'count', 'value' => (int) \App\Models\EventPage::query()->sum('flyers_made')];
        }
        if ($cash) {
            $fees = intdiv((int) \App\Models\EventOrder::query()->where('status', \App\Models\EventOrder::PAID)->sum('rezlify_fee'), 100);
            foreach ($current as $i => $row) {
                if ($row['key'] === 'earnedAll') {
                    $current[$i]['label'] = 'Earned to date (publishing, packs, book and ticket fees)';
                    $current[$i]['value'] += $fees;
                }
            }
            // Organisers' shares still with us, and payments waiting to be returned.
            $unpaid = (int) \App\Models\EventOrder::query()->where('status', \App\Models\EventOrder::PAID)
                ->where(fn ($q) => $q->whereNull('event_payout_id')->orWhereHas('payout', fn ($p) => $p->where('status', '!=', \App\Models\EventPayout::SUCCESSFUL)))
                ->sum('organiser_amount');
            $due = (int) \App\Models\EventOrder::query()->where('status', \App\Models\EventOrder::REFUND_DUE)->sum(\Illuminate\Support\Facades\DB::raw('coalesce(refund_amount, amount)'));
            $current[] = ['key' => 'eventsHeld', 'label' => 'Ticket and form money not yet paid out', 'unit' => 'naira', 'value' => intdiv($unpaid + $due, 100)];
        }

        return response()->json([
            'data' => [
                'period' => $period,
                'metrics' => $metrics,
                'now' => $current,
            ],
        ]);
    }
}
