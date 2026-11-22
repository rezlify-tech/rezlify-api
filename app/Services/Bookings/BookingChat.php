<?php

namespace App\Services\Bookings;

use App\Enums\MessageType;
use App\Events\MessageSent;
use App\Models\Booking;
use App\Models\Conversation;
use App\Models\Meeting;
use App\Models\Message;
use App\Models\User;
use App\Support\Emails;
use Illuminate\Support\Facades\DB;

/**
 * The project chat for a booking: one conversation between the customer (buyer) and the
 * artisan or professional (seller). They talk it through there before agreeing; quotes,
 * meetings and payment show up in it as cards and notes, so the whole job is in one thread.
 *
 * Talking counts as answering: when the artisan opens the chat or replies in it, a new
 * request becomes "accepted" (in discussion) and the 48-hour answer timer stops.
 */
class BookingChat
{
    /** Statuses where a new chat can't be opened (closed before anything was agreed). */
    public const CLOSED = [Booking::DECLINED, Booking::EXPIRED, Booking::CANCELLED];

    /** The booking's chat, if someone has opened it. */
    public static function find(Booking $booking): ?Conversation
    {
        return Conversation::where('booking_id', $booking->id)->first();
    }

    /**
     * Opens (or returns) the chat. The artisan opening it on a new request starts the discussion:
     * the request is answered and the customer is told.
     *
     * @return array{0: Conversation, 1: bool} the chat, and whether this answered the request
     */
    public static function open(Booking $booking, User $me): array
    {
        $booking->loadMissing(['shop', 'customer']);
        $artisanId = $booking->shop?->user_id;
        abort_unless($artisanId && in_array($me->id, [$booking->customer_id, $artisanId], true), 404);

        $other = User::withTrashed()->find($me->id === $artisanId ? $booking->customer_id : $artisanId);
        abort_if(! $other || $other->trashed(), 403, 'This person closed their account.');
        abort_if($me->hasBlocked($other), 403, 'You blocked this person. Unblock them to talk.');
        abort_if($other->hasBlocked($me), 403, "You can't message this person.");

        $existing = self::find($booking);
        if (! $existing) {
            abort_if(in_array($booking->status, self::CLOSED, true), 409, 'This request is closed, so there\'s nothing to discuss. Send a new one if you still need this done.');
            abort_if($booking->status === Booking::REQUESTED && $booking->expires_at?->isPast(), 409, 'This request has expired. The customer can send a new one.');
        }

        $conversation = $existing ?? DB::transaction(function () use ($booking, $me, $artisanId) {
            $conversation = Conversation::firstOrCreate(
                ['booking_id' => $booking->id],
                ['buyer_id' => $booking->customer_id, 'seller_id' => $artisanId, 'listing_id' => null, 'post_id' => null],
            );

            if ($conversation->wasRecentlyCreated) {
                // The first line: what the chat is about.
                $message = $conversation->messages()->create([
                    'sender_id' => $me->id,
                    'type' => MessageType::System,
                    'body' => "Chat about {$booking->tradeName()} request {$booking->reference}. Agree the details here, then the quote and payment keep everyone safe.",
                    'meta' => ['kind' => 'booking', 'bookingId' => $booking->id, 'event' => 'opened'],
                ]);
                $conversation->refresh()->markReadBy($me);
                self::announce($message, $conversation);
            }

            return $conversation;
        });

        $answered = $me->id === $artisanId && self::startDiscussion($booking);

        return [$conversation->refresh(), $answered];
    }

    /** The artisan sent a message in the chat: a waiting request is now being discussed. */
    public static function artisanSpoke(Conversation $conversation, User $me): void
    {
        if (! $conversation->booking_id || $conversation->seller_id !== $me->id) {
            return;
        }
        $booking = Booking::with(['shop', 'customer'])->find($conversation->booking_id);
        if ($booking) {
            self::startDiscussion($booking);
        }
    }

    /** A quote went out: a card in the chat (opening the chat if needed), from the artisan. */
    public static function quoteSent(Booking $booking): void
    {
        self::safely(function () use ($booking) {
            $booking->loadMissing('shop');
            $conversation = Conversation::firstOrCreate(
                ['booking_id' => $booking->id],
                ['buyer_id' => $booking->customer_id, 'seller_id' => $booking->shop->user_id, 'listing_id' => null, 'post_id' => null],
            );
            $total = intdiv((int) $booking->invoice_total, 100);

            self::post($conversation, $booking->shop->user_id, MessageType::Quote, 'Quote: ₦'.number_format($total), [
                'kind' => 'quote',
                'bookingId' => $booking->id,
                // A snapshot; the booking itself says whether it's still the current quote and if it's paid.
                'total' => $total,
                'customerTotal' => intdiv($booking->customerTotal(), 100),
                'lines' => count($booking->invoice_items ?? []),
                'dueOn' => $booking->due_on?->toDateString(),
                'sentAt' => $booking->invoiced_at?->toIso8601String(),
            ]);
        });
    }

    /** Paid: a note in the chat (if there is one), from the customer. */
    public static function paid(Booking $booking): void
    {
        self::safely(function () use ($booking) {
            $conversation = self::find($booking);
            if (! $conversation) {
                return;
            }
            $naira = '₦'.number_format(intdiv($booking->customerTotal(), 100));
            self::post($conversation, $booking->customer_id, MessageType::System, "Paid {$naira}. Rezlify holds the money until the work is done, then pays it out.", [
                'kind' => 'booking',
                'bookingId' => $booking->id,
                'event' => 'paid',
            ]);
        });
    }

    /**
     * A meeting set up from the booking or its chat: a card in the chat with the link.
     * Scheduled ones also email the other person straight away.
     */
    public static function meeting(Booking $booking, Meeting $meeting, User $by): void
    {
        self::safely(function () use ($booking, $meeting, $by) {
            [$conversation] = self::open($booking, $by);
            $when = $meeting->scheduled_for?->copy()->setTimezone('Africa/Lagos')->format('D j M, g:ia');

            self::post($conversation, $by->id, MessageType::Meeting, $when ? "Video meeting · {$when}" : 'Video meeting · now', [
                'kind' => 'meeting',
                'code' => $meeting->code,
                'title' => $meeting->title,
                'meetingKind' => $meeting->kind,
                'scheduledFor' => $meeting->scheduled_for?->toIso8601String(),
                'url' => $meeting->url(),
            ]);

            if ($meeting->kind === Meeting::SCHEDULED) {
                $other = User::find($conversation->otherParticipantId($by));
                Emails::meetingScheduled($meeting, $by, $other, $booking);
            }
        });
    }

    /* -------------------------------- helpers -------------------------------- */

    /** Requested → accepted (in discussion). Returns true if this answered it. */
    private static function startDiscussion(Booking $booking): bool
    {
        $answered = Booking::whereKey($booking->id)
            ->where('status', Booking::REQUESTED)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->update(['status' => Booking::ACCEPTED, 'responded_at' => now()]);

        if ($answered) {
            $booking->refresh();
            Emails::bookingDiscussing($booking);
        }

        return (bool) $answered;
    }

    private static function post(Conversation $conversation, string $senderId, MessageType $type, ?string $body, array $meta): Message
    {
        $message = $conversation->messages()->create([
            'sender_id' => $senderId,
            'type' => $type,
            'body' => $body,
            'meta' => $meta,
        ]);

        // Whoever caused it has seen it.
        $sender = User::find($senderId);
        if ($sender) {
            $conversation->refresh()->markReadBy($sender);
        }
        self::announce($message, $conversation);

        return $message;
    }

    private static function announce(Message $message, Conversation $conversation): void
    {
        try {
            broadcast(new MessageSent($message, $conversation->buyer_id, $conversation->seller_id));
        } catch (\Throwable $e) {
            report($e); // saved either way; the website picks it up on its next check
        }
    }

    /** Chat cards are a courtesy: never let them break the quote, payment or meeting. */
    private static function safely(callable $fn): void
    {
        try {
            $fn();
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            // e.g. someone blocked the other: no card, nothing else changes.
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
