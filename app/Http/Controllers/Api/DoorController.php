<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EventPage;
use App\Models\EventRegistration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Door staff scan tickets from a link, without the organiser's password. The phone keeps a list so it can go on
 * without a network. The list holds no ticket codes, phone numbers or email addresses, only a hash of each code.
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

    /** GET /api/door/list?since= : all tickets, or those that changed. */
    public function list(Request $request): JsonResponse
    {
        $event = $this->door($request);
        $now = now();
        $since = strtotime((string) $request->query('since'));
        $names = $event->tickets()->pluck('name', 'id');

        $rows = $event->registrations()->toBase()
            ->when($since, fn ($q) => $q->where('updated_at', '>=', Carbon::createFromTimestamp($since - 60)->setTimezone(config('app.timezone'))))
            ->orderBy('id')
            ->get(['code', 'name', 'event_ticket_type_id', 'checked_in_at', 'checked_in_gate', 'cancelled_at']);

        return response()->json([
            'event' => ['title' => $event->title, 'slug' => $event->slug, 'starts_at' => $event->starts_at?->toIso8601String(), 'venue' => $event->venue],
            'salt' => $event->id,
            'now' => $now->toIso8601String(),
            'tickets' => $rows->map(fn ($r) => [
                'h' => hash('sha256', $event->id.':'.$r->code),
                'n' => $r->name,
                't' => $names[$r->event_ticket_type_id] ?? null,
                'in' => $r->checked_in_at ? Carbon::parse($r->checked_in_at, config('app.timezone'))->toIso8601String() : null,
                'g' => $r->checked_in_gate,
                'x' => $r->cancelled_at !== null,
            ])->values(),
        ]);
    }

    /** POST /api/door/scans { gate, scans: [{ code, at, ref }] } */
    public function scans(Request $request): JsonResponse
    {
        $event = $this->door($request);
        $data = $request->validate([
            'gate' => ['required', 'string', 'max:60'],
            'scans' => ['required', 'array', 'max:200'],
            'scans.*.code' => ['required', 'string', 'max:20'],
            'scans.*.at' => ['required', 'date'],
            'scans.*.ref' => ['required', 'string', 'max:40'],
        ]);
        $names = $event->tickets()->pluck('name', 'id');

        $results = array_map(function (array $scan) use ($event, $data, $names) {
            $code = Str::upper(trim($scan['code']));
            $ticket = $event->registrations()->where('code', $code)->first();
            if (! $ticket) {
                return ['ref' => $scan['ref'], 'code' => $code, 'result' => 'unknown', 'name' => null, 'ticket' => null, 'at' => null, 'gate' => null];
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
                'at' => $ticket->checked_in_at?->toIso8601String(),
                'gate' => $ticket->checked_in_gate,
            ];
        }, array_values($data['scans']));

        return response()->json(['results' => $results]);
    }

    /** The event a door link opens. It stops three days after the event. */
    private function door(Request $request): EventPage
    {
        $token = (string) $request->header('X-Door-Token');
        $event = strlen($token) === 40 ? EventPage::query()->where('door_token', $token)->live()->first() : null;
        // 410, not 404: a phone throws away its guest list only when we are sure the link has ended.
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
