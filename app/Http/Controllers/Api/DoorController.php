<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EventPage;
use App\Models\EventRegistration;
use App\Support\LiveCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Door staff scan tickets from a link, without the organiser's password. Nobody is let in without the server
 * saying so, so a ticket gets in once however many phones scan it. No guest list is sent to the phones.
 */
class DoorController extends Controller
{
    /** POST /api/me/events/{id}/door : make the link, or replace it. */
    public function store(Request $request, string $id): JsonResponse
    {
        $event = $this->mine($request, $id);
        abort_unless($event->kind === 'event', 422, 'Only events have a door.');
        $event->forceFill(['door_token' => Str::random(40)])->save();

        return response()->json(['data' => ['token' => $event->door_token]]);
    }

    /** DELETE /api/me/events/{id}/door : every phone using the link stops. */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $this->mine($request, $id)->forceFill(['door_token' => null])->save();

        return response()->json(['data' => ['token' => null]]);
    }

    /** GET /api/door/list : the event's name and how many are in. */
    public function list(Request $request): JsonResponse
    {
        $event = $this->door($request);
        $coming = fn () => $event->registrations()->whereNull('cancelled_at');

        return response()->json([
            'event' => ['title' => $event->title, 'slug' => $event->slug],
            'in' => $coming()->whereNotNull('checked_in_at')->count(),
            'total' => $coming()->count(),
        ]);
    }

    /** POST /api/door/scans { gate, scans: [{ code, at, ref }] } */
    public function scans(Request $request): JsonResponse
    {
        $event = $this->door($request);
        $data = $request->validate([
            'gate' => ['required', 'string', 'max:60'],
            'scans' => ['required', 'array', 'max:200'],
            'scans.*.code' => ['required', 'string', 'max:60'],
            'scans.*.override' => ['sometimes', 'boolean'],
            'scans.*.at' => ['required', 'date'],
            'scans.*.ref' => ['required', 'string', 'max:40'],
        ]);
        $names = $event->tickets()->pluck('name', 'id');

        $results = array_map(function (array $scan) use ($event, $data, $names) {
            $live = LiveCode::read(trim($scan['code']));
            $code = $live ? trim($scan['code']) : Str::upper(trim($scan['code']));
            $ticket = $live ? $event->registrations()->whereKey($live['id'])->first() : $event->registrations()->where('code', $code)->first();
            if ($ticket && $live && ! LiveCode::genuine($ticket, $live)) {
                $ticket = null;
            }
            if (! $ticket) {
                return ['ref' => $scan['ref'], 'code' => $code, 'result' => 'unknown', 'name' => null, 'ticket' => null, 'at' => null, 'gate' => null];
            }

            // A live ticket gets in with the code on its screen now, or after staff have seen ID.
            if ($event->live_tickets && $ticket->checked_in_at === null && $ticket->cancelled_at === null
                && ! ($live && LiveCode::fresh($live['window'])) && ! ($scan['override'] ?? false)) {
                return ['ref' => $scan['ref'], 'code' => $code, 'result' => 'not_live', 'name' => $ticket->name, 'ticket' => $names[$ticket->event_ticket_type_id] ?? null, 'seat' => $ticket->seat_label, 'at' => null, 'gate' => null];
            }

            // A phone's clock may be wrong: keep its time only if it is believable.
            $at = Carbon::parse($scan['at'])->setTimezone(config('app.timezone'));
            if ($at->isFuture() || $at->lt(now()->subDays(2))) {
                $at = now();
            }

            // Of two phones scanning the same ticket, only one gets to let them in.
            $first = EventRegistration::query()->whereKey($ticket->id)->whereNull('checked_in_at')->whereNull('cancelled_at')
                ->update(['checked_in_at' => $at, 'checked_in_gate' => $data['gate'], 'checked_in_ref' => $scan['ref']]) === 1;
            $ticket->refresh();

            $result = match (true) {
                $ticket->cancelled_at !== null => 'refunded',
                $first || $ticket->checked_in_ref === $scan['ref'] => 'in',
                default => 'used',
            };

            return [
                'ref' => $scan['ref'],
                'code' => $code,
                'result' => $result,
                'name' => $ticket->name,
                'ticket' => $names[$ticket->event_ticket_type_id] ?? null,
                'seat' => $ticket->seat_label,
                'at' => $ticket->checked_in_at?->toIso8601String(),
                'gate' => $ticket->checked_in_gate,
            ];
        }, array_values($data['scans']));

        return response()->json(['results' => $results]);
    }

    /** POST /api/door/undo { ref } : the person just let in was the wrong one. Only the phone that let them in knows the number. */
    public function undo(Request $request): JsonResponse
    {
        $event = $this->door($request);
        $data = $request->validate(['ref' => ['required', 'string', 'max:40']]);
        $undone = $event->registrations()->where('checked_in_ref', $data['ref'])
            ->update(['checked_in_at' => null, 'checked_in_gate' => null, 'checked_in_ref' => null]);
        abort_if($undone === 0, 422, 'That ticket was not let in from this phone.');

        return response()->json(['ok' => true]);
    }

    /** The event a door link opens. It stops three days after the event. */
    private function door(Request $request): EventPage
    {
        $token = (string) $request->header('X-Door-Token');
        $event = strlen($token) === 40 ? EventPage::query()->where('door_token', $token)->live()->first() : null;
        // 410, not 404: a phone shows that the link has ended only when we are sure of it.
        abort_if($event === null, 410, 'This door link has been turned off. Ask the organiser for a new one.');
        $end = $event->ends_at ?? $event->starts_at;
        abort_if($end !== null && $end->copy()->addDays(3)->isPast(), 410, 'This event is over, so the door link has ended.');

        return $event;
    }

    private function mine(Request $request, string $id): EventPage
    {
        return EventPage::query()->where('user_id', $request->user()->id)->findOrFail($id);
    }
}
