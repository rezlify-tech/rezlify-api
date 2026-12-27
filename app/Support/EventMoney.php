<?php

namespace App\Support;

use App\Models\EventOrder;
use App\Models\EventPage;
use App\Models\EventPayout;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * One event's money, for its organiser: what was taken, what came off, what reached the bank and what is still to come.
 *
 * Everything is added up from the orders themselves, in kobo, so the parts always add back to the whole:
 * taken - refunded = commission + paystack + yours, and yours = sent + on the way + waiting.
 */
class EventMoney
{
    private const ZONE = 'Africa/Lagos';

    /** Sales only. A payment that arrived after the seats had gone was never a sale: it has no booking. */
    private static function sales(EventPage $event)
    {
        return DB::table('event_orders')->where('event_page_id', $event->id)->whereNotNull('event_registration_id')
            ->whereIn('status', [EventOrder::PAID, EventOrder::REFUND_DUE, EventOrder::REFUNDED]);
    }

    public static function report(EventPage $event): array
    {
        $payouts = EventPayout::query()->where('event_page_id', $event->id)->orderByDesc('id')->get();
        $byPayout = $payouts->keyBy('id');
        $names = $event->tickets()->pluck('name', 'id');

        $sum = ['taken' => 0, 'refunded' => 0, 'sent_back' => 0, 'commission' => 0, 'paystack' => 0, 'yours' => 0, 'sent' => 0, 'on_the_way' => 0, 'waiting' => 0];
        $count = ['tickets' => 0, 'payments' => 0, 'refunded_tickets' => 0];
        $types = [];
        $days = [];
        $waiting = [];
        // Asked once, not once per order: a big show has tens of thousands of them.
        $stopped = $event->isStopped();
        $after = self::payableAfter($event);
        $dates = [];
        $dues = [];

        foreach (self::sales($event)->lazyById(2000) as $o) {
            $amount = (int) $o->amount;
            $sum['taken'] += $amount;
            if ($o->status !== EventOrder::PAID) {
                $sum['refunded'] += $amount;
                $sum['sent_back'] += (int) $o->refund_amount;
                $count['refunded_tickets'] += (int) $o->quantity;

                continue;
            }

            $yours = (int) $o->organiser_amount;
            $sum['commission'] += (int) $o->rezlify_fee;
            $sum['paystack'] += $amount - (int) $o->rezlify_fee - $yours;
            $sum['yours'] += $yours;
            $count['tickets'] += (int) $o->quantity;
            $count['payments']++;

            $type = (int) $o->event_ticket_type_id;
            $types[$type] ??= ['name' => $names[$type] ?? 'A ticket you removed', 'tickets' => 0, 'taken' => 0, 'yours' => 0];
            $types[$type]['tickets'] += (int) $o->quantity;
            $types[$type]['taken'] += $amount;
            $types[$type]['yours'] += $yours;

            // Lagos keeps one offset all year, so every payment in the same hour falls on the same day.
            $day = $dates[substr((string) $o->paid_at, 0, 13)] ??= self::local($o->paid_at)?->format('Y-m-d') ?? '';
            $days[$day] ??= ['date' => $day, 'tickets' => 0, 'taken' => 0];
            $days[$day]['tickets'] += (int) $o->quantity;
            $days[$day]['taken'] += $amount;

            $payout = $o->event_payout_id ? $byPayout->get($o->event_payout_id) : null;
            if ($payout?->status === EventPayout::SUCCESSFUL) {
                $sum['sent'] += $yours;
            } elseif ($payout?->status === EventPayout::PROCESSING) {
                $sum['on_the_way'] += $yours;
            } elseif ($yours > 0) {
                $sum['waiting'] += $yours;
                $why = self::why($o, $payout, $stopped, $after, $dues);
                $waiting[$why] = ($waiting[$why] ?? 0) + $yours;
            }
        }

        uasort($types, fn ($a, $b) => $b['taken'] <=> $a['taken']);
        krsort($days);
        arsort($waiting);
        $banks = $payouts->isEmpty() ? collect() : DB::table('payout_accounts')->whereIn('id', $payouts->pluck('payout_account_id')->filter())->get()->keyBy('id');
        $money = fn (array $row) => array_map(fn ($v) => is_int($v) ? $v / 100 : $v, $row);

        return [
            'title' => $event->title,
            'kind' => $event->kind,
            'totals' => $money($sum) + $count,
            'waiting' => array_map(fn ($why, $kobo) => ['why' => $why, 'amount' => $kobo / 100], array_keys($waiting), $waiting),
            'ticket_types' => array_values(array_map(fn (array $t) => ['name' => $t['name'], 'tickets' => $t['tickets'], 'taken' => $t['taken'] / 100, 'yours' => $t['yours'] / 100], $types)),
            'days' => array_values(array_map(fn (array $d) => ['date' => $d['date'], 'tickets' => $d['tickets'], 'taken' => $d['taken'] / 100], $days)),
            'transfers' => $payouts->whereIn('status', [EventPayout::SUCCESSFUL, EventPayout::PROCESSING])->values()->map(fn (EventPayout $p) => [
                'amount' => $p->amount / 100,
                'state' => $p->status === EventPayout::SUCCESSFUL ? 'sent' : 'sending',
                'at' => ($p->sent_at ?? $p->created_at)?->toIso8601String(),
                'bank' => ($bank = $banks->get($p->payout_account_id)) ? "{$bank->bank_name} ****{$bank->account_last4}" : null,
                'reference' => $p->provider_reference,
            ])->all(),
        ];
    }

    /** When the event's money may first leave, or null when it goes out after each sale. */
    private static function payableAfter(EventPage $event): ?CarbonInterface
    {
        $end = $event->ends_at ?? $event->starts_at;

        return AppSettings::get('event_release_when') === 'after_sale' || ! $end
            ? null
            : $end->copy()->addHours((int) AppSettings::get('event_release_hours'))->timezone(self::ZONE);
    }

    /** Why this order's money has not left yet, in words for the organiser. */
    private static function why(object $order, ?EventPayout $payout, bool $stopped, ?CarbonInterface $after, array &$dues): string
    {
        if ($order->refund_requested_at !== null && $order->refund_declined_at === null) {
            return 'A buyer has asked for a refund. Answer it to release this money.';
        }
        if ($stopped) {
            return 'On hold while our team looks at this event.';
        }
        if ($payout) {
            return match ($payout->failure_reason) {
                'Waiting for the organiser’s ID to be approved' => 'Waiting for your ID to be approved.',
                'No bank account on file' => 'Add a bank account in Earnings to receive it.',
                'Waiting to be sent', null => 'Ready. It is sent within a few minutes.',
                default => 'The bank transfer did not go through. It will be tried again.',
            };
        }

        return $dues[(string) $order->release_at] ??= (function () use ($order, $after) {
            $due = self::local($order->release_at);
            if ($after && (! $due || $after->gt($due))) {
                $due = $after;
            }

            return $due && $due->isFuture() ? 'Due from '.$due->format('j M Y').'.' : 'Ready. It is sent within a few minutes.';
        })();
    }

    private static function local(?string $stored): ?CarbonInterface
    {
        return $stored ? Carbon::parse($stored, config('app.timezone'))->timezone(self::ZONE) : null;
    }

    /** The totals with nobody's name in them, to show a sponsor or partner. */
    public static function summaryRows(EventPage $event): array
    {
        $r = self::report($event);
        $t = $r['totals'];
        $n = fn (float|int $v) => number_format((float) $v, 2, '.', '');
        $rows = [
            ['Money report', $r['title']],
            ['Made on', now()->timezone(self::ZONE)->format('j M Y, H:i').' (Lagos)'],
            [],
            ['', 'Naira'],
            ['Money taken', $n($t['taken'])],
            ['Refunded', $n($t['refunded'])],
            ['Rezlify commission', $n($t['commission'])],
            ['Paystack charges', $n($t['paystack'])],
            ['Organiser receives', $n($t['yours'])],
            ['Sent to bank', $n($t['sent'])],
            ['On the way', $n($t['on_the_way'])],
            ['Still to be sent', $n($t['waiting'])],
            [],
            ['Ticket', 'Tickets sold', 'Money taken', 'Organiser receives'],
        ];
        foreach ($r['ticket_types'] as $type) {
            $rows[] = [$type['name'], $type['tickets'], $n($type['taken']), $n($type['yours'])];
        }
        $rows[] = [];
        $rows[] = ['Date', 'Tickets sold', 'Money taken'];
        foreach (array_reverse($r['days']) as $day) {
            $rows[] = [$day['date'], $day['tickets'], $n($day['taken'])];
        }
        $rows[] = [];
        $rows[] = ['Sent to bank on', 'Amount', 'Bank', 'Reference'];
        foreach (array_reverse($r['transfers']) as $transfer) {
            $rows[] = [$transfer['state'] === 'sent' ? Carbon::parse($transfer['at'])->timezone(self::ZONE)->format('Y-m-d') : 'On the way', $n($transfer['amount']), $transfer['bank'], $transfer['reference']];
        }

        return $rows;
    }

    /** Every payment on its own line, for the books. Refunded ones are marked, with nothing left for anyone. */
    public static function paymentRows(EventPage $event): \Generator
    {
        $names = $event->tickets()->pluck('name', 'id');
        $payouts = EventPayout::query()->where('event_page_id', $event->id)->get()->keyBy('id');
        $n = fn (int $kobo) => number_format($kobo / 100, 2, '.', '');

        yield ['Paid on', 'Name', 'Email', 'Phone', 'Ticket', 'Tickets', 'Paid', 'Status', 'Sent back to buyer', 'Rezlify commission', 'Paystack charge', 'Organiser receives', 'Sent to bank on', 'Reference'];
        foreach (self::sales($event)->lazyById(1000) as $o) {
            $paid = $o->status === EventOrder::PAID;
            $payout = $paid && $o->event_payout_id ? $payouts->get($o->event_payout_id) : null;

            yield [
                self::local($o->paid_at)?->format('Y-m-d H:i'), $o->name, $o->email, $o->phone, $names[(int) $o->event_ticket_type_id] ?? '', (int) $o->quantity,
                $n((int) $o->amount), $paid ? 'Paid' : 'Refunded', $paid ? '' : $n((int) $o->refund_amount),
                $paid ? $n((int) $o->rezlify_fee) : '0.00',
                $paid ? $n((int) $o->amount - (int) $o->rezlify_fee - (int) $o->organiser_amount) : '0.00',
                $paid ? $n((int) $o->organiser_amount) : '0.00',
                $payout?->status === EventPayout::SUCCESSFUL ? $payout->sent_at?->timezone(self::ZONE)->format('Y-m-d') : '',
                $o->reference,
            ];
        }
    }
}
