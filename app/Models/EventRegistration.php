<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventRegistration extends Model
{
    protected $fillable = ['event_ticket_type_id', 'name', 'email', 'phone', 'answers', 'wants_updates'];

    protected $attributes = ['seat_no' => null, 'seat_label' => null];

    protected function casts(): array
    {
        return ['answers' => 'array', 'wants_updates' => 'boolean', 'checked_in_at' => 'datetime', 'cancelled_at' => 'datetime', 'seat_no' => 'integer'];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(EventPage::class, 'event_page_id');
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(EventTicketType::class, 'event_ticket_type_id');
    }

    /** A short code that is easy to read out at the door (no 0, O, 1, I or L). */
    public static function newCode(): string
    {
        $letters = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        do {
            $code = '';
            for ($i = 0; $i < 10; $i++) {
                $code .= $letters[random_int(0, strlen($letters) - 1)];
            }
        } while (self::query()->where('code', $code)->exists());

        return $code;
    }
}
