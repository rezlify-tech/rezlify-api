<?php

namespace App\Models;

use App\Enums\MessageType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Message extends Model
{
    protected $fillable = ['conversation_id', 'sender_id', 'reply_to_id', 'type', 'body', 'meta', 'flagged', 'safety_code'];

    protected $touches = ['conversation'];

    protected function casts(): array
    {
        return [
            'type' => MessageType::class,
            'meta' => 'array',
            'flagged' => 'boolean',
            'unsent_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Message $message) {
            // Quick scam checks on the words; the AI check runs afterwards for money talk and photos.
            // Notes and cards Rezlify writes itself (system, quote, meeting) aren't checked.
            $ours = in_array($message->type, [\App\Enums\MessageType::System, \App\Enums\MessageType::Quote, \App\Enums\MessageType::Meeting], true);
            if (! $message->safety_code && $message->body && ! $ours) {
                $message->safety_code = \App\Support\ScamPatterns::check((string) $message->body);
            }
            $message->flagged = $message->flagged || $message->safety_code !== null;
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
        return $this->belongsTo(User::class, 'sender_id')->withTrashed();
    }

    public function replyTo(): BelongsTo
    {
        return $this->belongsTo(Message::class, 'reply_to_id');
    }

    public function isUnsent(): bool
    {
        return $this->unsent_at !== null;
    }

    /** Your own text or photo, not yet deleted, and recent enough (config rezlify.chat.unsend_minutes). */
    public function canBeUnsentBy(User $user): bool
    {
        return $this->sender_id === $user->getKey()
            && ! $this->isUnsent()
            && in_array($this->type, [MessageType::Text, MessageType::Image], true)
            && $this->created_at->gt(now()->subMinutes((int) config('rezlify.chat.unsend_minutes', 60)));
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
