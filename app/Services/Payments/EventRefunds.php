<?php

namespace App\Services\Payments;

use App\Models\EventOrder;
use App\Models\EventPage;
use App\Models\EventPayout;
use App\Models\EventRegistration;
use App\Models\EventTicketType;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Refunds are the organiser's decision. We can only send money back while we still hold it, and the buyer gets
 * what they paid less Paystack's charge, which Paystack does not return.
 */
class EventRefunds
{
    public static function amount(EventOrder $order): int
    {
        return max(0, (int) $order->amount - (int) $order->provider_fee);
    }

    /** Paid, and not sent to the organiser or on its way there. */
    public static function held(EventOrder $order): bool
    {
        if ($order->status !== EventOrder::PAID) {
            return false;
        }

        return ! $order->event_payout_id
            || EventPayout::query()->whereKey($order->event_payout_id)->value('status') === EventPayout::FAILED;
    }

    /** Everyone on a booking, the buyer first. */
    public static function people(EventOrder $order): Collection
    {
        if (! $order->event_registration_id) {
            return collect();
        }

        return EventRegistration::query()->where('id', $order->event_registration_id)
            ->orWhere('booked_with', $order->event_registration_id)->orderBy('id')->get();
    }

    public static function checkedIn(EventOrder $order): bool
    {
        return self::people($order)->contains(fn (EventRegistration $r) => $r->checked_in_at !== null);
    }

    /**
     * What the ticket page says about money back, or nothing.
     *
     * @return array{state: string, until: ?string, amount_naira: float}|null
     */
    public static function forBuyer(EventRegistration $registration, EventPage $event): ?array
    {
        $order = EventOrder::query()->where('event_registration_id', $registration->booked_with ?? $registration->id)
            ->whereIn('status', [EventOrder::PAID, EventOrder::REFUND_DUE, EventOrder::REFUNDED])->first();
        if (! $order) {
            return null;
        }

        $state = null;
        if ($registration->cancelled_at !== null) {
            $state = 'refunded';
        } elseif ($registration->booked_with === null && $order->status === EventOrder::PAID) {
            if ($order->refund_declined_at !== null) {
                $state = 'declined';
            } elseif ($order->refund_requested_at !== null) {
                $state = 'asked';
            } elseif ($order->refundOpen($event) && self::held($order) && ! self::checkedIn($order)) {
                $state = 'open';
            }
        }

        return $state === null ? null : [
            'state' => $state,
            'until' => $state === 'open' ? $order->refundDeadline($event)?->toIso8601String() : null,
            'amount_naira' => ($order->refund_amount ?? self::amount($order)) / 100,
        ];
    }

    /** The buyer asks. Their money then waits until the organiser answers. */
    public function ask(EventOrder $order, string $reason): void
    {
        DB::transaction(function () use ($order, $reason) {
            $locked = EventOrder::query()->lockForUpdate()->findOrFail($order->id);
            $event = EventPage::query()->findOrFail($locked->event_page_id);
            abort_unless($locked->status === EventOrder::PAID, 422, 'This payment has already been refunded.');
            abort_if($locked->refund_requested_at !== null, 422, 'You have already asked for a refund.');
            abort_if($locked->refund_days === null, 422, 'This ticket can’t be refunded here. Please contact the organiser.');
            abort_unless($locked->refundOpen($event), 422, 'The time to ask for a refund has passed.');
            abort_if(self::checkedIn($locked), 422, 'This ticket has already been used at the entrance.');
            $this->takeOutOfPayout($locked);
            $locked->update(['refund_requested_at' => now(), 'refund_reason' => $reason]);
        });
    }

    /** The organiser says yes: the tickets stop working and the money goes back within a few minutes. */
    public function refund(EventOrder $order): EventOrder
    {
        return DB::transaction(function () use ($order) {
            $locked = EventOrder::query()->lockForUpdate()->findOrFail($order->id);
            $event = EventPage::query()->lockForUpdate()->findOrFail($locked->event_page_id);
            abort_unless($locked->status === EventOrder::PAID, 422, 'This payment has already been refunded.');
            abort_if(self::checkedIn($locked), 422, 'Someone on this booking has already checked in, so it can’t be refunded here.');
            $this->takeOutOfPayout($locked);
            $locked->update(['status' => EventOrder::REFUND_DUE, 'refund_amount' => self::amount($locked)]);

            $gone = self::people($locked)->filter(fn (EventRegistration $r) => $r->cancelled_at === null);
            if ($gone->isNotEmpty()) {
                EventRegistration::query()->whereIn('id', $gone->pluck('id'))->update(['cancelled_at' => now(), 'seat_no' => null]);
                // Their places can be taken by someone else.
                $event->decrement('registrations_count', min($gone->count(), (int) $event->registrations_count));
                $ticket = EventTicketType::query()->lockForUpdate()->find($locked->event_ticket_type_id);
                $ticket?->decrement('registrations_count', min($gone->count(), (int) $ticket->registrations_count));
            }

            return $locked;
        });
    }

    public function decline(EventOrder $order): EventOrder
    {
        return DB::transaction(function () use ($order) {
            $locked = EventOrder::query()->lockForUpdate()->findOrFail($order->id);
            abort_unless($locked->status === EventOrder::PAID && $locked->refund_requested_at !== null && $locked->refund_declined_at === null, 422, 'There is no request waiting for an answer.');
            $locked->update(['refund_declined_at' => now()]);

            return $locked;
        });
    }

    /** Money gathered for a transfer that hasn't gone yet can still be taken back out of it. */
    private function takeOutOfPayout(EventOrder $order): void
    {
        if (! $order->event_payout_id) {
            return;
        }
        $payout = EventPayout::query()->lockForUpdate()->find($order->event_payout_id);
        abort_if($payout !== null && $payout->status !== EventPayout::FAILED, 422, 'This money has already been sent to the organiser.');
        $order->update(['event_payout_id' => null]);
        if (! $payout) {
            return;
        }
        $left = max(0, (int) $payout->amount - (int) $order->organiser_amount);
        if ($left === 0) {
            $payout->delete();

            return;
        }
        $payout->forceFill(['amount' => $left])->save();
    }
}
