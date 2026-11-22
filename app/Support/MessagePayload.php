<?php

namespace App\Support;

use App\Enums\MessageType;
use App\Models\Message;

/**
 * One chat message as the website sees it. Used by the API response and the live update,
 * so both always have the same shape. ("isMine" is added per person by MessageResource.)
 * Load the replyTo relation first when sending a list.
 */
class MessagePayload
{
    public static function make(Message $m): array
    {
        $meta = $m->meta ?? [];
        $unsent = $m->isUnsent();

        return [
            'id' => $m->id,
            'conversationId' => $m->conversation_id,
            'type' => $m->type->value,
            // Deleted for everyone: the content is never sent again (it stays in the database for reports).
            'body' => $unsent ? null : $m->body,
            'image' => ! $unsent && isset($meta['path']) ? [
                'url' => ImageStore::url($meta['path']),
                'width' => $meta['width'] ?? null,
                'height' => $meta['height'] ?? null,
            ] : null,
            // Voice call notes: "Missed voice call", "Voice call · 02:34".
            'call' => ($meta['kind'] ?? null) === 'call' ? [
                'status' => $meta['status'] ?? null,
                'durationSeconds' => (int) ($meta['durationSeconds'] ?? 0),
                'callerId' => $meta['callerId'] ?? null,
            ] : null,
            // Buy now updates ("Paid ₦…", "Order complete…"): shown as a note that links to the order.
            'order' => ($meta['kind'] ?? null) === 'order' && isset($meta['orderId']) ? [
                'id' => $meta['orderId'],
                'status' => $meta['status'] ?? null,
            ] : null,
            // Project chats: a quote card (live status comes from the booking itself)…
            'quote' => ! $unsent && ($meta['kind'] ?? null) === 'quote' ? [
                'bookingId' => $meta['bookingId'] ?? null,
                'total' => (int) ($meta['total'] ?? 0),
                'customerTotal' => (int) ($meta['customerTotal'] ?? 0),
                'lines' => (int) ($meta['lines'] ?? 0),
                'dueOn' => $meta['dueOn'] ?? null,
                'sentAt' => $meta['sentAt'] ?? null,
            ] : null,
            // …a video meeting card with its link…
            'meeting' => ! $unsent && ($meta['kind'] ?? null) === 'meeting' ? [
                'code' => $meta['code'] ?? null,
                'title' => $meta['title'] ?? null,
                'kind' => $meta['meetingKind'] ?? null,
                'scheduledFor' => $meta['scheduledFor'] ?? null,
                'url' => $meta['url'] ?? null,
            ] : null,
            // …and booking notes ("Paid ₦…") that link to the booking.
            'booking' => ($meta['kind'] ?? null) === 'booking' && isset($meta['bookingId']) ? [
                'id' => $meta['bookingId'],
                'event' => $meta['event'] ?? null,
            ] : null,
            'replyTo' => $m->reply_to_id && $m->relationLoaded('replyTo') && $m->replyTo ? [
                'id' => $m->replyTo->id,
                'senderId' => $m->replyTo->sender_id,
                'preview' => self::preview($m->replyTo),
            ] : null,
            'deleted' => $unsent,
            'senderId' => $m->sender_id,
            'flagged' => ! $unsent && (bool) $m->flagged,
            // Why: shown to the person who received it as a matching safety tip (null = general tip).
            'safety' => ! $unsent && $m->flagged ? $m->safety_code : null,
            'createdAt' => $m->created_at->toIso8601String(),
        ];
    }

    /** Short text for quotes and the inbox: "Photo", "Deleted message", or the first line of text. */
    public static function preview(Message $m): string
    {
        if ($m->isUnsent()) {
            return 'Deleted message';
        }
        if ($m->type === MessageType::Quote || $m->type === MessageType::Meeting) {
            return (string) $m->body; // "Quote: ₦25,000", "Video meeting · Fri 27 Nov, 3:00pm"
        }
        if ($m->type === MessageType::Image) {
            return $m->body ? 'Photo: '.mb_strimwidth($m->body, 0, 80, '…') : 'Photo';
        }

        return mb_strimwidth(trim((string) $m->body), 0, 120, '…');
    }
}
