<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EventOrder;
use App\Models\EventPage;
use App\Models\EventRegistration;
use App\Services\EventConfirmation;
use App\Services\Payments\EventRefunds;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/** A buyer asks for their money back; the organiser decides. */
class EventRefundController extends Controller
{
    public function __construct(private EventRefunds $refunds) {}

    /** POST /api/events/{slug}/tickets/{code}/refund { email, reason } */
    public function ask(Request $request, string $slug, string $code): JsonResponse
    {
        $event = EventPage::query()->where('slug', $slug)->where('status', '!=', 'draft')->live()->firstOrFail();
        $registration = EventRegistration::query()->where('event_page_id', $event->id)->where('code', Str::upper($code))->firstOrFail();
        abort_if($registration->cancelled_at !== null, 422, 'This ticket has already been refunded.');
        abort_if($registration->booked_with !== null, 422, 'Only the person who paid can ask for a refund.');
        $order = EventOrder::query()->where('event_registration_id', $registration->id)->where('status', EventOrder::PAID)->first();
        abort_if($order === null, 422, 'There is no payment on this ticket.');

        $data = $request->validate([
            'email' => ['required', 'email', 'max:160'],
            'reason' => ['required', 'string', 'min:3', 'max:300'],
        ], ['reason.required' => 'Say why you want a refund.', 'reason.min' => 'Say why you want a refund.', 'email.required' => 'Give the email address you paid with.']);

        // A ticket code is seen by others; the email it was bought with is not.
        $key = 'refund-ask:'.$order->id;
        abort_if(RateLimiter::tooManyAttempts($key, 5), 429, 'Too many tries. Please wait an hour.');
        if (Str::lower(trim($data['email'])) !== Str::lower($order->email)) {
            RateLimiter::hit($key, 3600);
            throw ValidationException::withMessages(['email' => 'That is not the email address used to pay.']);
        }

        $reason = trim(strip_tags($data['reason']));
        $this->refunds->ask($order, $reason);

        $sum = self::naira(EventRefunds::amount($order));
        $this->mail($event->user?->email, 'Refund request: '.Str::limit($event->title, 80),
            "{$order->name} is asking for a refund for {$event->title}.\n\nReason: {$reason}\n\nIf you agree, {$sum} goes back to them from your ticket money.\n\nOpen Studio, then Events, to refund or decline:\n".$this->studio()."\n\nTheir money stays with us until you answer.\n");

        return response()->json(['message' => 'Sent to the organiser. We’ll email you their answer.', 'data' => EventRefunds::forBuyer($registration, $event)], 201);
    }

    /** GET /api/me/events/{id}/refunds */
    public function index(Request $request, string $id): JsonResponse
    {
        $event = $this->mine($request, $id);
        $asked = EventOrder::query()->where('event_page_id', $event->id)->whereNotNull('refund_requested_at')
            ->orderByDesc('refund_requested_at')->limit(200)->get();
        $tickets = $event->tickets()->pluck('name', 'id');

        $rows = $asked->map(fn (EventOrder $o) => [
            'id' => $o->id,
            'name' => $o->name,
            'email' => $o->email,
            'phone' => $o->phone,
            'ticket' => $tickets[$o->event_ticket_type_id] ?? null,
            'quantity' => (int) $o->quantity,
            'paid_naira' => (int) $o->amount / 100,
            'refund_naira' => ($o->refund_amount ?? EventRefunds::amount($o)) / 100,
            'reason' => $o->refund_reason,
            'asked_at' => $o->refund_requested_at->toIso8601String(),
            'state' => $o->status !== EventOrder::PAID ? 'refunded' : ($o->refund_declined_at ? 'declined' : 'waiting'),
        ])->sortBy(fn (array $r) => $r['state'] === 'waiting' ? 0 : 1)->values();

        return response()->json(['data' => $rows, 'held' => $this->held($event)->count()]);
    }

    /** POST /api/me/events/{id}/refunds/{order}/approve */
    public function approve(Request $request, string $id, int $order): JsonResponse
    {
        $event = $this->mine($request, $id);
        $done = $this->refunds->refund($this->order($event, $order));
        $this->tellBuyer($event, $done);

        return response()->json(['message' => 'Refunded. The money goes back to them in 3 to 10 working days.']);
    }

    /** POST /api/me/events/{id}/refunds/{order}/decline */
    public function decline(Request $request, string $id, int $order): JsonResponse
    {
        $event = $this->mine($request, $id);
        $done = $this->refunds->decline($this->order($event, $order));
        $this->mail($done->email, 'Your refund request: '.Str::limit($event->title, 80),
            "Hello {$done->name},\n\nThe organiser of {$event->title} did not agree to a refund. Your ticket is still valid.\n\nIf you have questions, contact the organiser.\n", $event);

        return response()->json(['message' => 'Declined. We’ve emailed them.']);
    }

    /** POST /api/me/events/{id}/refunds/all { confirm: true } : the event is cancelled. */
    public function all(Request $request, string $id): JsonResponse
    {
        $event = $this->mine($request, $id);
        $request->validate(['confirm' => ['required', 'accepted']]);

        // Stop new sales first, so nobody pays while the money is going back.
        DB::transaction(fn () => EventPage::query()->lockForUpdate()->findOrFail($event->id)
            ->forceFill(['status' => 'closed', 'refunded_all_at' => now()])->save());

        $told = [];
        $left = 0;
        foreach ($this->held($event)->get() as $order) {
            try {
                $told[] = $this->refunds->refund($order);
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException) {
                $left++;

                continue;
            }
        }
        $done = count($told);
        // Many buyers means many emails, so they go after the organiser has their answer.
        dispatch(function () use ($event, $told) {
            foreach ($told as $order) {
                $this->tellBuyer($event, $order, true);
            }
        })->afterResponse();

        $message = "Registration is closed and {$done} ".($done === 1 ? 'payment is' : 'payments are').' being refunded.';
        if ($left > 0) {
            $message .= " {$left} could not be, because the ticket was already used or the money is on its way to you.";
        }

        return response()->json(['message' => $message, 'refunded' => $done, 'left' => $left]);
    }

    /** Payments we still hold, so they can still be sent back. */
    private function held(EventPage $event)
    {
        return EventOrder::query()->where('event_page_id', $event->id)->where('status', EventOrder::PAID)
            ->where(fn ($q) => $q->whereNull('event_payout_id')
                ->orWhereHas('payout', fn ($p) => $p->where('status', \App\Models\EventPayout::FAILED)))
            ->orderBy('id');
    }

    private function tellBuyer(EventPage $event, EventOrder $order, bool $cancelled = false): void
    {
        $sum = self::naira((int) $order->refund_amount);
        $why = $cancelled ? "{$event->title} has been cancelled by the organiser." : "Your refund for {$event->title} has been approved.";
        $tickets = $cancelled ? 'Your ticket no longer works.' : ($order->quantity > 1 ? 'The tickets on this booking no longer work.' : 'Your ticket no longer works.');
        if ($event->kind === 'form') {
            $why = "Your refund for {$event->title} has been approved.";
            $tickets = '';
        }
        $this->mail($order->email, 'Your refund: '.Str::limit($event->title, 80),
            trim("Hello {$order->name},\n\n{$why} {$sum} is going back the way you paid. It usually arrives in 3 to 10 working days.\n\nPaystack's charge for the payment is not returned. {$tickets}")."\n", $event);
    }

    private function mail(?string $to, string $subject, string $text, ?EventPage $event = null): void
    {
        if (! $to) {
            return;
        }
        try {
            Mail::raw($text, function ($message) use ($to, $subject, $event) {
                $message->to($to)->subject($subject);
                if ($event) {
                    EventConfirmation::dress($message, $event);
                }
            });
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function studio(): string
    {
        return rtrim((string) config('rezlify.web_url'), '/').'/account/events';
    }

    private static function naira(int $kobo): string
    {
        return '₦'.number_format($kobo / 100, $kobo % 100 === 0 ? 0 : 2);
    }

    private function order(EventPage $event, int $id): EventOrder
    {
        return EventOrder::query()->where('event_page_id', $event->id)->findOrFail($id);
    }

    private function mine(Request $request, string $id): EventPage
    {
        return EventPage::query()->where('user_id', $request->user()->id)->findOrFail($id);
    }
}
