<?php

namespace App\Services;

use App\Models\EventPage;
use App\Models\EventRegistration;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/** The email after a free registration. A failed email never undoes a registration. */
class EventConfirmation
{
    /** The other tickets one person booked, to pass on. Empty when there are none. */
    public static function others(EventPage $event, EventRegistration $registration): string
    {
        $others = EventRegistration::query()->where('booked_with', $registration->id)->orderBy('id')->get();
        if ($others->isEmpty()) {
            return '';
        }
        $base = rtrim((string) config('rezlify.web_url'), '/').'/e/'.$event->slug.'?t=';
        $lines = $others->map(fn ($o) => "{$o->name}: {$base}{$o->code} (code {$o->code})".($o->seat_label ? ", {$o->seat_label}" : ''))->implode("\n");

        return "\nTickets for the others. Send each person theirs:\n{$lines}\n\nEach person may be asked for a means of identification matching the name on their ticket, at the venue or when joining online.\n";
    }

    /** Each extra person who gave an email address gets their own ticket, after the page has its answer. */
    public static function sendToOthers(EventPage $event, EventRegistration $booker): void
    {
        $others = EventRegistration::query()->where('booked_with', $booker->id)->whereNotNull('email')->orderBy('id')->get();
        if ($others->isEmpty()) {
            return;
        }
        dispatch(function () use ($event, $others) {
            foreach ($others as $other) {
                self::send($event, $other, $other->email);
            }
        })->afterResponse();
    }

    /** Puts the organiser's name on an email and sends replies to them. The address itself stays ours. */
    public static function dress($message, EventPage $event)
    {
        if ($event->sender_name) {
            $name = str_contains(Str::lower($event->sender_name), 'rezlify') ? $event->sender_name : "{$event->sender_name} via Rezlify";
            $message->from((string) config('mail.from.address'), $name);
        }
        if ($event->reply_to) {
            $message->replyTo($event->reply_to, $event->sender_name ?: null);
        }

        return $message;
    }

    public static function send(EventPage $event, EventRegistration $registration, string $to): void
    {
        // Anyone can type any address, so one address gets only a few of these a day.
        $key = 'event-mail:'.sha1($to);
        if (RateLimiter::tooManyAttempts($key, 3)) {
            return;
        }
        RateLimiter::hit($key, 86400);

        $title = Str::limit($event->title, 80);
        $hello = $registration->name ? "Hello {$registration->name}," : 'Hello,';
        if ($event->kind === 'form') {
            $subject = "We got your response: {$title}";
            $body = "{$hello}\n\nYour response to {$title} has been sent.\n\nReference: {$registration->code}\n";
        } else {
            $link = rtrim((string) config('rezlify.web_url'), '/').'/e/'.$event->slug.'?t='.$registration->code;
            $join = $event->is_online && $event->join_url ? "Join online: {$event->join_url}\n" : '';
            $subject = "Your ticket: {$title}";
            $body = "{$hello}\n\nYou're registered for {$title}.\n\nTicket code: {$registration->code}\nOpen your ticket: {$link}\n{$join}\nKeep this ticket for the event. You may be asked for a valid ID before you are let in.\n";
            $body .= self::others($event, $registration);
        }

        try {
            \App\Support\TicketMail::send($event, $registration, $body, fn ($message) => self::dress($message->to($to)->subject($subject), $event));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
