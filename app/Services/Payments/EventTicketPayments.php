<?php

namespace App\Services\Payments;

use App\Models\EventOrder;
use App\Models\EventPage;
use App\Models\EventRegistration;
use App\Support\AppSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/** Buying a ticket. A notice is never trusted on its own: we ask Paystack before counting money, and only once. */
class EventTicketPayments
{
    public function __construct(private Paystack $paystack) {}

    /**
     * Keeps a seat for a while and starts the payment.
     *
     * @return array{order: EventOrder, url: string}
     *
     * @throws PaymentUnavailable
     */
    public function start(EventOrder $order, EventPage $event): array
    {
        $callback = rtrim((string) config('rezlify.web_url'), '/').'/e/'.$event->slug.'?paid='.$order->reference;

        try {
            $started = $this->paystack->initialize($order->reference, $order->amount, $order->email, $callback, [
                'purpose' => 'event_ticket',
                'event_id' => $event->id,
            ]);
        } catch (PaymentUnavailable $e) {
            $order->delete();

            throw $e;
        }

        return ['order' => $order, 'url' => $started['url']];
    }

    /** Asks Paystack about an order still waiting (or one that ran out of time). Safe to call any number of times. */
    public function sync(EventOrder $order): EventOrder
    {
        if (! in_array($order->status, [EventOrder::PENDING, EventOrder::EXPIRED], true)) {
            return $order;
        }

        $seen = $this->paystack->verify($order->reference);
        if ($seen['status'] === 'success' && $seen['currency'] === 'NGN') {
            $this->settle($order, (int) $seen['amount'], (int) ($seen['fees'] ?? 0));
        }
        // Still unpaid after the hold: let the seat go. When Paystack can't be asked, wait.
        if ($seen['status'] !== 'unknown' && $order->created_at->lte(now()->subMinutes(EventOrder::HOLD_MINUTES))) {
            EventOrder::query()->whereKey($order->id)->where('status', EventOrder::PENDING)->update(['status' => EventOrder::EXPIRED]);
        }

        return $order->fresh();
    }

    /** Money arrived: make the ticket, or mark the money to go back if there is no seat left. */
    public function settle(EventOrder $order, int $amount, int $fees = 0): void
    {
        $registration = DB::transaction(function () use ($order, $amount, $fees) {
            $event = EventPage::query()->lockForUpdate()->find($order->event_page_id);
            $locked = EventOrder::query()->lockForUpdate()->find($order->id);
            if (! $event || ! $locked || ! in_array($locked->status, [EventOrder::PENDING, EventOrder::EXPIRED], true) || $amount < $locked->amount) {
                return null;
            }

            $ticket = $event->tickets()->whereKey($locked->event_ticket_type_id)->first();
            $others = $locked->people ?? [];
            $n = 1 + count($others);
            $full = ! $ticket
                || $event->isStopped()
                || ($event->refunded_all_at !== null && $locked->created_at->lte($event->refunded_all_at))
                || ($event->capacity !== null && $event->registrations_count + $n > $event->capacity)
                || ($ticket->capacity !== null && $ticket->registrations_count + $n > $ticket->capacity);
            if ($full) {
                $locked->update(['status' => EventOrder::REFUND_DUE, 'paid_at' => now(), 'provider_fee' => $fees]);

                return null;
            }

            $registration = new EventRegistration([
                'event_ticket_type_id' => $ticket->id,
                'name' => $locked->name,
                'email' => $locked->email,
                'phone' => $locked->phone,
                'answers' => $locked->answers,
                'wants_updates' => $locked->wants_updates,
            ]);
            $registration->event_page_id = $event->id;
            $registration->code = EventRegistration::newCode();
            $registration->save();
            foreach ($others as $person) {
                $person = is_string($person) ? ['name' => $person, 'answers' => []] : $person;
                $extra = new EventRegistration(['event_ticket_type_id' => $ticket->id, 'wants_updates' => false] + $person);
                $extra->event_page_id = $event->id;
                $extra->code = EventRegistration::newCode();
                $extra->booked_with = $registration->id;
                $extra->save();
            }
            $event->increment('registrations_count', $n);
            $ticket->increment('registrations_count', $n);
            \App\Support\Seating::give($ticket, $registration);

            $locked->update([
                'status' => EventOrder::PAID,
                'paid_at' => now(),
                'event_registration_id' => $registration->id,
                'release_at' => $this->holdForRefunds($locked, $event, $this->releaseAt($event)),
            ] + EventOrder::split($locked->amount, $fees));

            return $registration;
        });

        if ($registration) {
            $this->email($registration);
            $event = EventPage::query()->find($registration->event_page_id);
            if ($event?->send_email) {
                \App\Services\EventConfirmation::sendToOthers($event, $registration);
            }
        }
    }

    /** Money a buyer may still ask for is never sent to the organiser. */
    private function holdForRefunds(EventOrder $order, EventPage $event, $release)
    {
        if ($order->refund_days === null) {
            return $release;
        }
        $until = $event->kind === 'event' && $event->starts_at
            ? $event->starts_at->copy()->subDays($order->refund_days)
            : now()->addDays($order->refund_days);

        return $until->gt($release) ? $until : $release;
    }

    private function releaseAt(EventPage $event)
    {
        $hours = (int) AppSettings::get('event_release_hours');
        if (AppSettings::get('event_release_when') === 'after_sale') {
            return now()->addHours($hours);
        }

        $end = $event->ends_at ?? $event->starts_at;

        // A form has no date: one day's payments go out together.
        return $end ? $end->copy()->addHours($hours) : now()->addHours($hours)->endOfDay();
    }

    /** The buyer's ticket, in case they never come back to the page. A failed email never undoes a sale. */
    private function email(EventRegistration $registration): void
    {
        try {
            $event = EventPage::query()->find($registration->event_page_id);
            if (! $event->send_email) {
                return;
            }
            $link = rtrim((string) config('rezlify.web_url'), '/').'/e/'.$event->slug.'?t='.$registration->code;
            $title = Str::limit($event->title, 80);

            if ($event->kind === 'form') {
                \App\Support\TicketMail::send(
                    $event,
                    $registration,
                    "Hello {$registration->name},\n\nYour payment for {$title} is confirmed, and your response has been sent.\n\nReference: {$registration->code}\n",
                    fn ($message) => \App\Services\EventConfirmation::dress($message->to($registration->email)->subject("Payment received: {$title}"), $event),
                    true,
                );

                return;
            }
            $join = $event->is_online && $event->join_url ? "Join online: {$event->join_url}\n" : '';

            \App\Support\TicketMail::send(
                $event,
                $registration,
                "Hello {$registration->name},\n\nYour payment is confirmed. You're going to {$title}.\n\nTicket code: {$registration->code}\nOpen your ticket: {$link}\n{$join}\nKeep this ticket for the event. You may be asked for a valid ID before you are let in.\n".\App\Services\EventConfirmation::others($event, $registration),
                fn ($message) => \App\Services\EventConfirmation::dress($message->to($registration->email)->subject("Your ticket: {$title}"), $event),
                true,
            );
        } catch (Throwable $e) {
            report($e);
        }
    }
}
