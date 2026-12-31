<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One publish of a hosted website. */
class HostedVersion extends Model
{
    protected $guarded = [];

    protected $casts = ['number' => 'integer', 'files' => 'integer', 'bytes' => 'integer'];
}
