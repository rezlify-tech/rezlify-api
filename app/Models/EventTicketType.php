<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventTicketType extends Model
{
    protected $fillable = ['name', 'price_naira', 'capacity', 'position'];

    protected $attributes = ['price_naira' => 0, 'registrations_count' => 0];

    protected function casts(): array
    {
        return ['price_naira' => 'integer', 'capacity' => 'integer', 'registrations_count' => 'integer'];
    }
}
