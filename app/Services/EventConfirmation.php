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
            $body = "{$hello}\n\nYou're registered for {$title}.\n\nTicket code: {$registration->code}\nOpen your ticket: {$link}\n{$join}\nKeep this ticket for the event.\n";
        }

        try {
            Mail::raw($body, fn ($message) => $message->to($to)->subject($subject));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
