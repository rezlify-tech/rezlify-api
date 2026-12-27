<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A web address a website used to have. Visitors to it are sent to the new one, and nobody else can take it. */
class SiteOldName extends Model
{
    protected $fillable = ['site_id', 'name'];

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }
}
