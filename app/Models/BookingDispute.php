<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A customer says something went wrong with a paid job. The money stays held until staff decide. */
class BookingDispute extends Model
{
    public const REASONS = [
        'not_done' => "The job wasn't done",
        'poor_work' => 'The work was poor or unfinished',
        'not_as_agreed' => "It wasn't what we agreed",
        'damage' => 'Something was damaged',
        'other' => 'Something else',
    ];

    protected $fillable = ['booking_id', 'opened_by', 'reason', 'description', 'status', 'outcome', 'refund_amount', 'resolution_note', 'resolved_by', 'resolved_at'];

    protected function casts(): array
    {
        return ['refund_amount' => 'integer', 'resolved_at' => 'datetime'];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function reasonLabel(): string
    {
        return self::REASONS[$this->reason] ?? $this->reason;
    }
}
