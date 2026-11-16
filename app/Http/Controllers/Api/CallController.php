<?php

namespace App\Http\Controllers\Api;

use App\Enums\CallStatus;
use App\Enums\MessageType;
use App\Events\CallAccepted;
use App\Events\CallEnded;
use App\Events\CallIncoming;
use App\Events\MessageSent;
use App\Http\Controllers\Controller;
use App\Models\Call;
use App\Models\Conversation;
use App\Models\User;
use App\Support\IceServers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * In-app voice calls. This controller handles ringing and the call record;
 * the voice itself flows browser to browser (WebRTC), set up over the call.{id} live channel.
 */
class CallController extends Controller
{
    /** GET /api/calls/ice: connection details for the voice line. */
    public function ice(Request $request): JsonResponse
    {
        return response()->json(['iceServers' => IceServers::for($request->user()->id)]);
    }

    /** POST /api/conversations/{id}/calls: ring the other person in this chat. */
    public function start(Request $request, int $conversationId): JsonResponse
    {
        $me = $request->user();
        $conversation = Conversation::with('listing')->find($conversationId);
        if (! $conversation || ! $conversation->isParticipant($me)) {
            abort(404, 'Conversation not found.');
        }

        $other = User::findOrFail($conversation->otherParticipantId($me));
        if (! $other->isActive()) {
            abort(403, "This account isn't active, so you can't call them.");
        }
        if ($me->hasBlocked($other)) {
            abort(403, 'You blocked this person. Unblock them to call.');
        }
        if ($other->hasBlocked($me)) {
            abort(403, "You can't call this person.");
        }

        $this->expireStaleRinging([$me->id, $other->id]);

        if (Call::open()->involving($me->id)->exists()) {
            abort(409, "You're already on a call.");
        }
        if (Call::open()->involving($other->id)->exists()) {
            abort(409, "{$other->name} is on another call. Try again in a few minutes.");
        }

        $call = Call::create([
            'conversation_id' => $conversation->id,
            'caller_id' => $me->id,
            'callee_id' => $other->id,
        ]);

        // Fresh from the database so the ring shows the caller's current photo and verified badge.
        $caller = User::findOrFail($me->id);
        $this->announce(new CallIncoming($call->refresh(), $caller, $conversation->listing?->title));

        return response()->json([
            'call' => $this->present($call),
            'iceServers' => IceServers::for($me->id),
        ], 201);
    }

    /** POST /api/calls/{id}/accept: the person being called picks up. */
    public function accept(Request $request, int $id): JsonResponse
    {
        $me = $request->user();

        $call = DB::transaction(function () use ($me, $id) {
            $call = Call::lockForUpdate()->find($id);
            if (! $call || $call->callee_id !== $me->id) {
                abort(404, 'Call not found.');
            }
            if ($call->status !== CallStatus::Ringing || $call->created_at->lt(now()->subSeconds(Call::RING_SECONDS + 15))) {
                abort(410, 'This call has ended.');
            }

            $call->forceFill(['status' => CallStatus::Active, 'answered_at' => now()])->save();

            return $call;
        });

        $this->announce(new CallAccepted($call));

        return response()->json([
            'call' => $this->present($call),
            'iceServers' => IceServers::for($me->id),
        ]);
    }

    /** POST /api/calls/{id}/decline */
    public function decline(Request $request, int $id): JsonResponse
    {
        $me = $request->user();
        $call = $this->findFor($me, $id);

        if ($call->callee_id !== $me->id) {
            abort(403, 'Only the person being called can decline.');
        }

        $call = $this->close($call, CallStatus::Declined, 'declined');

        return response()->json(['call' => $this->present($call)]);
    }

    /**
     * POST /api/calls/{id}/end  { reason?: hung_up | no_answer | connection_failed }
     * Hanging up, cancelling while it rings, or giving up after no answer. Safe to call twice.
     */
    public function end(Request $request, int $id): JsonResponse
    {
        $me = $request->user();
        $call = $this->findFor($me, $id);
        $reason = $request->validate([
            'reason' => ['nullable', 'in:hung_up,no_answer,connection_failed'],
        ])['reason'] ?? 'hung_up';

        if (! $call->status->isOpen()) {
            return response()->json(['call' => $this->present($call)]);
        }

        if ($call->status === CallStatus::Ringing) {
            $call = match (true) {
                $me->id === $call->callee_id => $this->close($call, CallStatus::Declined, 'declined'),
                $reason === 'no_answer' => $this->close($call, CallStatus::Missed, 'no_answer'),
                default => $this->close($call, CallStatus::Cancelled, 'cancelled'),
            };
        } else {
            $call = $reason === 'connection_failed'
                ? $this->close($call, CallStatus::Failed, 'connection_failed')
                : $this->close($call, CallStatus::Ended, 'hung_up');
        }

        return response()->json(['call' => $this->present($call)]);
    }

    /** GET /api/calls/{id}: current state, e.g. after a page refresh. */
    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json(['call' => $this->present($this->findFor($request->user(), $id))]);
    }

    /* -------------------------------- helpers -------------------------------- */

    private function findFor(User $me, int $id): Call
    {
        $call = Call::find($id);
        if (! $call || ! $call->isParticipant($me)) {
            abort(404, 'Call not found.');
        }

        return $call;
    }

    /** Finish a call once, write the note in the chat, and tell both people. */
    private function close(Call $call, CallStatus $status, string $reason): Call
    {
        $closed = DB::transaction(function () use ($call, $status, $reason) {
            $call = Call::lockForUpdate()->findOrFail($call->id);
            if (! $call->status->isOpen()) {
                return null; // already closed by the other side
            }

            $duration = $call->answered_at ? (int) $call->answered_at->diffInSeconds(now(), true) : 0;

            $call->forceFill([
                'status' => $status,
                'end_reason' => $reason,
                'ended_at' => now(),
                'duration_seconds' => $status === CallStatus::Ended || $status === CallStatus::Failed ? $duration : 0,
            ])->save();

            $note = $call->conversation->messages()->create([
                'sender_id' => $call->caller_id,
                'type' => MessageType::System,
                'body' => $this->noteText($call),
                'meta' => [
                    'kind' => 'call',
                    'callId' => $call->id,
                    'status' => $call->status->value,
                    'durationSeconds' => $call->duration_seconds,
                    'callerId' => $call->caller_id,
                ],
            ]);

            // The caller has "seen" their own call note. The person called has too, unless they missed it.
            $conversation = $call->conversation->refresh();
            $conversation->markReadBy($call->caller);
            if ($status !== CallStatus::Missed) {
                $conversation->markReadBy($call->callee);
            }

            return [$call, $note, $conversation];
        });

        if ($closed === null) {
            return $call->refresh();
        }

        [$call, $note, $conversation] = $closed;

        $this->announce(new CallEnded($call));
        $this->announce(new MessageSent($note, $conversation->buyer_id, $conversation->seller_id), toOthers: false);

        return $call;
    }

    private function noteText(Call $call): string
    {
        return match ($call->status) {
            CallStatus::Ended => 'Voice call · '.gmdate($call->duration_seconds >= 3600 ? 'G:i:s' : 'i:s', $call->duration_seconds),
            CallStatus::Missed => 'Missed voice call',
            CallStatus::Declined => 'Declined voice call',
            CallStatus::Cancelled => 'Cancelled voice call',
            CallStatus::Failed => 'Voice call could not connect',
            default => 'Voice call',
        };
    }

    /** Ringing calls that nobody ended (closed tab, lost signal) become missed. */
    private function expireStaleRinging(array $userIds): void
    {
        Call::query()
            ->where('status', CallStatus::Ringing)
            ->where('created_at', '<', now()->subSeconds(Call::RING_SECONDS + 15))
            ->where(fn ($q) => $q->whereIn('caller_id', $userIds)->orWhereIn('callee_id', $userIds))
            ->get()
            ->each(fn (Call $call) => $this->close($call, CallStatus::Missed, 'no_answer'));

        // Active calls left open for hours (both tabs closed) are ended.
        Call::query()
            ->where('status', CallStatus::Active)
            ->where('answered_at', '<', now()->subHours(3))
            ->where(fn ($q) => $q->whereIn('caller_id', $userIds)->orWhereIn('callee_id', $userIds))
            ->get()
            ->each(fn (Call $call) => $this->close($call, CallStatus::Failed, 'connection_failed'));
    }

    private function present(Call $call): array
    {
        return [
            'id' => $call->id,
            'conversationId' => $call->conversation_id,
            'callerId' => $call->caller_id,
            'calleeId' => $call->callee_id,
            'status' => $call->status->value,
            'answeredAt' => $call->answered_at?->toIso8601String(),
            'endedAt' => $call->ended_at?->toIso8601String(),
            'durationSeconds' => $call->duration_seconds,
            'endReason' => $call->end_reason,
            'expiresAt' => $call->created_at?->copy()->addSeconds(Call::RING_SECONDS)->toIso8601String(),
        ];
    }

    /** Live updates are best-effort: a Reverb hiccup must never fail the request. */
    private function announce(object $event, bool $toOthers = true): void
    {
        try {
            $pending = broadcast($event);
            if ($toOthers) {
                $pending->toOthers();
            }
            unset($pending); // sends now, inside the try
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
