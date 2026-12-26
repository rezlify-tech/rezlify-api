<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EventRegistration;
use App\Support\ClientIp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/** Anyone can ask whether a ticket code is real. It says little about the holder: a first name and an initial. */
class TicketCheckController extends Controller
{
    /** GET /api/tickets/{code}/check */
    public function show(Request $request, string $code): JsonResponse
    {
        $key = 'ticket-check:'.ClientIp::from($request);
        abort_if(RateLimiter::tooManyAttempts($key, 30), 429, 'Too many checks. Please wait a minute.');
        RateLimiter::hit($key, 60);

        $ticket = EventRegistration::query()->where('code', Str::upper($code))->first();
        $event = $ticket?->event;
        abort_if($event === null || $event->status === 'draft', 404, 'We can’t find that code. It is not a ticket made on Rezlify.');

        $status = match (true) {
            $event->isStopped() => 'stopped',
            $ticket->cancelled_at !== null => 'refunded',
            $ticket->checked_in_at !== null => 'used',
            default => 'valid',
        };

        return response()->json(['data' => [
            'status' => $status,
            'code' => $ticket->code,
            'name' => self::masked($ticket->name),
            'ticket' => $ticket->ticket?->name,
            'seat' => $ticket->seat_label,
            'live' => (bool) $event->live_tickets,
            'used_at' => $status === 'used' ? $ticket->checked_in_at->toIso8601String() : null,
            'event' => [
                'title' => $event->title,
                'slug' => $status === 'stopped' ? null : $event->slug,
                'kind' => $event->kind,
                'starts_at' => $event->starts_at?->toIso8601String(),
                'venue' => $event->venue,
                'city' => $event->city,
            ],
        ]]);
    }

    private static function masked(?string $name): ?string
    {
        $words = preg_split('/\s+/u', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY);
        if (! $words) {
            return null;
        }

        return $words[0].(count($words) > 1 ? ' '.Str::upper(Str::substr(end($words), 0, 1)).'.' : '');
    }
}
