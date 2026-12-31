<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A visitor's report about a hosted website. */
class HostedReport extends Model
{
    protected $guarded = [];

    protected $casts = ['handled_at' => 'datetime'];
}
