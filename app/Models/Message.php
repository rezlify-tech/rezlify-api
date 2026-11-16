<?php

namespace App\Models;

use App\Enums\MessageType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Message extends Model
{
    protected $fillable = ['conversation_id', 'sender_id', 'type', 'body', 'meta', 'flagged'];

    protected $touches = ['conversation'];

    protected function casts(): array
    {
        return [
            'type' => MessageType::class,
            'meta' => 'array',
            'flagged' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Message $message) {
            $message->flagged = $message->flagged || static::looksRisky((string) $message->body);
        });

        static::created(function (Message $message) {
            $message->conversation()->update([
                'last_message_at' => $message->created_at,
                'last_message_id' => $message->id,
            ]);
        });
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    /**
     * Catches phone numbers, account numbers and "pay outside" talk, so we can
     * warn the buyer to keep payment on Rezlify.
     */
    public static function looksRisky(string $body): bool
    {
        $digits = preg_replace('/\D/', '', $body);
        if (strlen($digits) >= 10) {
            return true;
        }

        return (bool) preg_match(
            '/\b(whatsapp|account\s*(no|number)|send\s*(money|it)\s*to|pay\s*(me\s*)?(direct|outside)|transfer\s*to\s*my)\b/i',
            $body
        );
    }
}
