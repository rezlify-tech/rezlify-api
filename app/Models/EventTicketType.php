<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventTicketType extends Model
{
    protected $fillable = ['name', 'price_naira', 'capacity', 'position', 'seating', 'seat_plan'];

    protected $attributes = ['price_naira' => 0, 'registrations_count' => 0, 'seating' => null, 'seat_plan' => null];

    protected function casts(): array
    {
        return ['price_naira' => 'integer', 'capacity' => 'integer', 'registrations_count' => 'integer', 'seat_plan' => 'array'];
    }

    /** One payment buys every seat at a table. */
    public function wholeTable(): bool
    {
        return $this->seating === 'tables' && (bool) ($this->seat_plan['whole'] ?? false);
    }
}
