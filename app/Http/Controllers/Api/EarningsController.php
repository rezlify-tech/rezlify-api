<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BookSale;
use App\Models\BookSalePayout;
use App\Models\SiteOrder;
use App\Models\SiteOrderPayout;
use App\Support\AppSettings;
use App\Support\OwnerSite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Everything the signed-in person has earned on Rezlify Studio: money from website orders and from books readers bought.
 * Works with no website at all (an author who only sells books). All amounts are kobo.
 */
class EarningsController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $siteIds = OwnerSite::sites($request)->pluck('id');

        // Website orders, across every website the person owns.
        $paid = fn () => SiteOrder::query()->whereIn('site_id', $siteIds)->where('payment_status', SiteOrder::PAID);
        $sitePayouts = fn () => SiteOrderPayout::query()->whereHas('order', fn ($q) => $q->whereIn('site_id', $siteIds));
        $website = [
            'waiting' => (int) $paid()->whereIn('status', [SiteOrder::NEW, SiteOrder::CONFIRMED])->sum('owner_amount'),
            'on_its_way' => (int) $paid()->where('status', SiteOrder::COMPLETED)->whereDoesntHave('payout', fn ($q) => $q->where('status', SiteOrderPayout::SUCCESSFUL))->sum('owner_amount'),
            'paid_out' => (int) $sitePayouts()->where('status', SiteOrderPayout::SUCCESSFUL)->sum('amount'),
        ];

        // Books: paid, not refunded, not yet paid out. "Waiting" is before the release time, "on its way" after it.
        $sales = fn () => BookSale::query()->where('user_id', $user->id)->where('status', BookSale::PAID)->whereNull('refunded_at');
        $notPaidOut = fn ($query) => $query->whereDoesntHave('payout', fn ($p) => $p->where('status', BookSalePayout::SUCCESSFUL));
        $books = [
            'waiting' => (int) $notPaidOut($sales())->where(fn ($q) => $q->whereNull('release_at')->orWhere('release_at', '>', now()))->sum('author_amount'),
            'on_its_way' => (int) $notPaidOut($sales())->whereNotNull('release_at')->where('release_at', '<=', now())->sum('author_amount'),
            'paid_out' => (int) BookSalePayout::query()->where('user_id', $user->id)->where('status', BookSalePayout::SUCCESSFUL)->sum('amount'),
            'sold' => $sales()->count(),
        ];

        // Event tickets sold.
        $ticketSales = fn () => \App\Models\EventOrder::query()->where('status', 'paid')->whereHas('event', fn ($q) => $q->where('user_id', $user->id));
        $ticketPayouts = fn () => \App\Models\EventPayout::query()->where('user_id', $user->id);
        $notSent = fn () => $ticketSales()->whereDoesntHave('payout', fn ($p) => $p->where('status', 'successful'));
        $events = [
            'waiting' => (int) $notSent()->where(fn ($q) => $q->where('release_at', '>', now())
                ->orWhere(fn ($w) => $w->whereNotNull('refund_requested_at')->whereNull('refund_declined_at')))->sum('organiser_amount'),
            'on_its_way' => (int) $notSent()->where('release_at', '<=', now())
                ->where(fn ($q) => $q->whereNull('refund_requested_at')->orWhereNotNull('refund_declined_at'))->sum('organiser_amount'),
            'paid_out' => (int) $ticketPayouts()->where('status', 'successful')->sum('amount'),
        ];

        $recent = $sitePayouts()->with('order:id,code')->latest()->limit(10)->get()
            ->map(fn (SiteOrderPayout $p) => [
                'source' => 'website',
                'label' => $p->order?->code ?? 'Website order',
                'amount' => (int) $p->amount,
                'status' => $p->status,
                'at' => ($p->sent_at ?? $p->created_at)?->toIso8601String(),
            ])
            ->concat(
                BookSalePayout::query()->where('user_id', $user->id)->with('sale.book')->latest()->limit(10)->get()
                    ->map(fn (BookSalePayout $p) => [
                        'source' => 'book',
                        'label' => $p->sale?->book?->title ?? 'Book sale',
                        'amount' => (int) $p->amount,
                        'status' => $p->status,
                        'at' => ($p->sent_at ?? $p->created_at)?->toIso8601String(),
                    ])
            )
            ->concat(
                $ticketPayouts()->with('event:id,title')->latest()->limit(10)->get()
                    ->map(fn ($p) => [
                        'source' => 'event',
                        'label' => $p->event?->title ?? 'Event tickets',
                        'amount' => (int) $p->amount,
                        'status' => $p->status,
                        'at' => ($p->sent_at ?? $p->created_at)?->toIso8601String(),
                    ])
            )
            ->sortByDesc('at')->take(10)->values();

        return response()->json(['data' => [
            'waiting' => $website['waiting'] + $books['waiting'] + $events['waiting'],
            'on_its_way' => $website['on_its_way'] + $books['on_its_way'] + $events['on_its_way'],
            'paid_out' => $website['paid_out'] + $books['paid_out'] + $events['paid_out'],
            'has_bank_account' => $user->defaultPayoutAccount()->exists(),
            'id_approved' => $user->identityVerification()->exists(),
            'has_website' => $siteIds->isNotEmpty(),
            'refunds_due' => SiteOrder::query()->whereIn('site_id', $siteIds)->where('payment_status', SiteOrder::REFUND_DUE)->count(),
            'release_hours' => (int) AppSettings::get('site_order_release_hours'),
            'book_release_hours' => (int) AppSettings::get('book_sale_release_hours'),
            'website' => $website,
            'books' => $books,
            'events' => $events + ['sold' => $ticketSales()->count()],
            'event_release_when' => AppSettings::get('event_release_when'),
            'event_release_hours' => (int) AppSettings::get('event_release_hours'),
            'recent' => $recent,
        ]]);
    }
}
