<?php

namespace App\Support;

use App\Models\EventPage;
use App\Models\EventRegistration;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\HtmlString;

/** Sends the designed email for a ticket or a form reply, with the same words as plain text for old mail apps. */
class TicketMail
{
    public static function send(EventPage $event, EventRegistration $registration, string $text, \Closure $address, bool $paid = false): void
    {
        $data = self::data($event, $registration, $paid);
        if ($data['live']) {
            $text = self::liveText($data);
        }
        if ($data['refundBy']) {
            $text .= "\nYou can ask for a refund until {$data['refundBy']}: {$data['link']}\n";
        }
        if ($data['seat']) {
            $text .= "\nYour seat: {$data['seat']}\n";
        }
        $html = view('emails.ticket', $data)->render();

        Mail::send(['html' => new HtmlString($html), 'raw' => $text], [], $address);
    }

    /** A live ticket's email sends people to their page, with no code to copy. */
    private static function liveText(array $data): string
    {
        $text = "Hello {$data['name']},\n\nYou're registered for {$data['title']}.\n\nThis is a live ticket. Open it on your phone at the entrance. A screenshot or printout will not work.\n{$data['link']}\n";
        if ($data['join']) {
            $text .= "\nJoin online: {$data['join']}\n";
        }
        foreach ($data['others'] as $other) {
            $text .= "\n{$other['name']}: {$other['link']}";
        }

        return $text."\nBring a valid ID. You may be asked for it before you are let in.\n";
    }

    public static function data(EventPage $event, EventRegistration $registration, bool $paid): array
    {
        $web = rtrim((string) config('rezlify.web_url'), '/');
        $page = "{$web}/e/{$event->slug}";
        $form = $event->kind === 'form';

        $accent = (string) ($event->theme['accent'] ?? '');
        $accent = preg_match('/^#[0-9a-fA-F]{6}$/', $accent) ? $accent : '#0a7a55';
        [$r, $g, $b] = sscanf($accent, '#%02x%02x%02x');
        $onAccent = (0.299 * $r + 0.587 * $g + 0.114 * $b) > 165 ? '#14201b' : '#ffffff';
        // A very pale colour can't be read as text on white.
        $ink = $onAccent === '#ffffff' ? $accent : '#14201b';

        $logo = ImageStore::url($event->logo_path);
        if ($logo && ! str_starts_with($logo, 'http')) {
            $logo = rtrim((string) config('app.url'), '/').'/'.ltrim($logo, '/');
        }

        $when = $event->starts_at?->copy()->timezone('Africa/Lagos')->format('D j M Y, g:i A');
        $where = $event->is_online ? 'Online' : collect([$event->venue, $event->city])->filter()->implode(', ');

        $order = $paid ? \App\Models\EventOrder::query()->where('event_registration_id', $registration->id)->where('status', \App\Models\EventOrder::PAID)->first() : null;

        $others = $form ? collect() : EventRegistration::query()->where('booked_with', $registration->id)->orderBy('id')->get()
            ->map(fn ($o) => ['name' => $o->name, 'code' => $o->code, 'seat' => $o->seat_label, 'link' => "{$page}?t={$o->code}"]);

        return [
            'form' => $form,
            'live' => ! $form && $event->live_tickets,
            'paid' => $paid,
            'refundBy' => $order && $order->refundOpen($event) ? $order->refundDeadline($event)->copy()->timezone('Africa/Lagos')->format('D j M Y, g:i A') : null,
            'accent' => $accent,
            'onAccent' => $onAccent,
            'ink' => $ink,
            'logo' => $logo,
            'organiser' => $event->sender_name,
            'canReply' => (bool) $event->reply_to,
            'title' => $event->title,
            'name' => $registration->name,
            'ticket' => $form ? null : $registration->ticket?->name,
            'seat' => $form ? null : $registration->seat_label,
            'code' => $registration->code,
            'when' => $when,
            'where' => $where,
            'link' => "{$page}?t={$registration->code}",
            'qr' => "{$page}/qr/{$registration->code}",
            'join' => ! $form && $event->is_online ? $event->join_url : null,
            'others' => $others,
        ];
    }
}
