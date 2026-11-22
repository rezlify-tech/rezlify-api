<?php

namespace App\Http\Controllers\Api;

use App\Events\MeetingEnded;
use App\Events\MeetingStarted;
use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Meeting;
use App\Models\User;
use App\Support\AppSettings;
use App\Support\IceServers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Video meetings with screen sharing. Up to meeting_max_people (4) people. Each account can host
 * meeting_minutes (35) of meetings a day: time counts from when someone else joins until the
 * meeting ends, so one that ends early leaves time for another.
 * Video flows browser to browser; the browsers set it up over the presence-meeting.{code} channel.
 *
 *   GET  /api/meetings/today                         can I start one today?
 *   POST /api/meetings          { title?, booking_id? }   start (or get back the one you have open)
 *   GET  /api/meetings/{code}                        the join screen
 *   POST /api/meetings/{code}/join                   join (or rejoin) → connection details
 *   POST /api/meetings/{code}/leave
 *   POST /api/meetings/{code}/end                    host: end it for everyone
 */
class MeetingController extends Controller
{
    public function today(Request $request): JsonResponse
    {
        $me = $request->user();
        $on = AppSettings::get('meetings') === 'on';
        $left = Meeting::minutesLeftToday($me->id);
        $open = $this->openFor($me);

        return response()->json(['data' => [
            'on' => $on,
            'minutesPerDay' => (int) AppSettings::get('meeting_minutes'),
            'minutesLeft' => $left,
            'canStart' => $open !== null || ($on && $left >= Meeting::MIN_MINUTES),
            'open' => $open ? $this->present($open, $me) : null,
            'maxPeople' => (int) AppSettings::get('meeting_max_people'),
        ]]);
    }

    public function start(Request $request): JsonResponse
    {
        $me = $request->user();
        abort_unless($me->isActive(), 403, 'Your account cannot do this right now. Please contact support.');
        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:80'],
            'booking_id' => ['nullable', 'string', 'size:26'],
        ]);

        // Already have one open: go back to it rather than starting another.
        if ($open = $this->openFor($me)) {
            return $this->joined($open, $me, 'Your meeting is still open.');
        }

        abort_unless(AppSettings::get('meetings') === 'on', 403, 'Starting meetings is switched off right now.');
        $left = Meeting::minutesLeftToday($me->id);
        abort_if($left < Meeting::MIN_MINUTES, 429, 'You\'ve used your '.AppSettings::get('meeting_minutes').' minutes of meetings for today. You can start again tomorrow, or join someone else\'s.');

        $booking = null;
        if (! empty($data['booking_id'])) {
            $booking = Booking::with('shop')->find($data['booking_id']);
            abort_unless($booking && ($booking->customer_id === $me->id || $booking->shop?->user_id === $me->id), 404, 'Booking not found.');
        }

        $meeting = DB::transaction(function () use ($me, $data, $booking, $left) {
            $meeting = new Meeting([
                'title' => isset($data['title']) && trim($data['title']) !== '' ? trim($data['title']) : ($booking ? "{$booking->tradeName()} · {$booking->reference}" : null),
                'booking_id' => $booking?->id,
                'max_people' => (int) AppSettings::get('meeting_max_people'),
                // What's left today; set again when the clock starts.
                'minutes' => $left,
            ]);
            $meeting->host_id = $me->id;
            $meeting->save();
            $meeting->participants()->create(['user_id' => $me->id, 'joined_at' => now()]);

            return $meeting;
        });

        return $this->joined($meeting->fresh(), $me, "Meeting ready. Share the link; your {$left} minutes start when someone joins.", 201);
    }

    public function show(Request $request, string $code): JsonResponse
    {
        $meeting = $this->find($code);

        return response()->json(['data' => $this->present($meeting, $request->user())]);
    }

    public function join(Request $request, string $code): JsonResponse
    {
        $me = $request->user();
        abort_unless($me->isActive(), 403, 'Your account cannot do this right now. Please contact support.');

        $started = false;
        $meeting = DB::transaction(function () use ($code, $me, &$started) {
            $m = Meeting::where('code', strtoupper($code))->lockForUpdate()->firstOrFail();
            abort_unless($m->isLive(), 410, 'This meeting has ended.');

            $mine = $m->participants()->where('user_id', $me->id)->first();
            if ($mine) {
                // Rejoining (e.g. after a dropped connection) doesn't use another start.
                $mine->forceFill(['left_at' => null])->save();
            } else {
                abort_if($m->present()->count() >= $m->max_people, 409, "This meeting is full ({$m->max_people} people).");
                $host = User::find($m->host_id);
                abort_if($host && ($host->hasBlocked($me) || $me->hasBlocked($host)), 403, "You can't join this meeting.");
                $m->participants()->create(['user_id' => $me->id, 'joined_at' => now()]);
            }

            // The second person: the clock starts now, with the host's time left today.
            if ($m->host_id !== $me->id && $m->counted_at === null) {
                $left = Meeting::minutesLeftToday($m->host_id, except: $m->id);
                abort_if($left < 1, 409, 'The person who started this meeting has no meeting time left today.');
                $m->forceFill(['counted_at' => now(), 'minutes' => $left, 'ends_at' => now()->addMinutes($left)])->save();
                $started = true;
            }

            return $m;
        });

        if ($started) {
            broadcast(new MeetingStarted($meeting));
        }

        return $this->joined($meeting->fresh(), $me, 'Joined.');
    }

    public function leave(Request $request, string $code): JsonResponse
    {
        $me = $request->user();
        $meeting = $this->find($code);
        $meeting->participants()->where('user_id', $me->id)->update(['left_at' => now()]);

        // Everyone gone from a meeting that had started: it's over.
        if ($meeting->status === Meeting::OPEN && $meeting->counted_at && ! $meeting->present()->exists()) {
            $this->close($meeting, 'empty');
        }

        return response()->json(['message' => 'You left the meeting.']);
    }

    public function end(Request $request, string $code): JsonResponse
    {
        $meeting = $this->find($code);
        abort_unless($meeting->host_id === $request->user()->id, 403, 'Only the person who started the meeting can end it for everyone.');
        if ($meeting->status === Meeting::OPEN) {
            $this->close($meeting, 'host');
        }

        return response()->json(['message' => 'Meeting ended.']);
    }

    /** Ends the meeting and closes everyone's call. Used here and by meetings:close. */
    public static function close(Meeting $meeting, string $reason): void
    {
        $closed = Meeting::whereKey($meeting->id)->where('status', Meeting::OPEN)
            ->update(['status' => Meeting::ENDED, 'ended_at' => now(), 'end_reason' => $reason]);
        if (! $closed) {
            return;
        }
        $meeting->participants()->whereNull('left_at')->update(['left_at' => now()]);
        broadcast(new MeetingEnded($meeting->fresh()));
    }

    private function openFor(User $me): ?Meeting
    {
        return Meeting::where('host_id', $me->id)->where('status', Meeting::OPEN)->latest()->get()->first(fn (Meeting $m) => $m->isLive());
    }

    private function find(string $code): Meeting
    {
        abort_unless(preg_match('/^[A-Za-z0-9]{6,12}$/', $code), 404);

        return Meeting::where('code', strtoupper($code))->firstOrFail();
    }

    private function joined(Meeting $meeting, User $me, string $message, int $status = 200): JsonResponse
    {
        return response()->json([
            'data' => $this->present($meeting, $me),
            'iceServers' => IceServers::for($me->id),
            'message' => $message,
        ], $status);
    }

    private function present(Meeting $m, User $me): array
    {
        $m->loadMissing(['host:id,name,avatar_path', 'participants.user:id,name,avatar_path', 'booking:id,reference,trade']);
        $present = $m->participants->whereNull('left_at');

        return [
            'code' => $m->code,
            'title' => $m->title,
            'host' => ['id' => $m->host_id, 'name' => $m->host?->name, 'avatarUrl' => $m->host?->avatar_url],
            'isHost' => $m->host_id === $me->id,
            'booking' => $m->booking ? ['id' => $m->booking->id, 'reference' => $m->booking->reference] : null,
            'live' => $m->isLive(),
            'status' => $m->isLive() ? ($m->counted_at ? 'live' : 'waiting') : 'ended',
            'endReason' => $m->end_reason,
            'maxPeople' => $m->max_people,
            'minutes' => $m->minutes,
            'startedAt' => $m->counted_at?->toIso8601String(),
            'endsAt' => $m->ends_at?->toIso8601String(),
            // Waiting meetings close after this if nobody joins.
            'closesAt' => $m->counted_at ? null : $m->created_at->copy()->addMinutes(Meeting::WAIT_MINUTES)->toIso8601String(),
            'people' => $present->map(fn ($p) => ['id' => $p->user_id, 'name' => $p->user?->name, 'avatarUrl' => $p->user?->avatar_url])->values(),
            'youAreIn' => $present->contains('user_id', $me->id),
            'full' => $present->count() >= $m->max_people && ! $present->contains('user_id', $me->id),
        ];
    }
}
