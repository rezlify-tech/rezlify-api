<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** One filled-in form from a website made with Rezlify AI. `fields` is a list of [label, value]. */
class RezaiEnquiry extends Model
{
    use HasUlids;

    protected $guarded = [];

    protected $casts = ['fields' => 'array', 'read_at' => 'datetime'];
}
