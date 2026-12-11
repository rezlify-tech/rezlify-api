<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A message a visitor sent from a business website's enquiry form. */
class SiteEnquiry extends Model
{
    public const NEW = 'new';

    public const CONTACTED = 'contacted';

    public const WON = 'won';

    public const LOST = 'lost';

    protected $fillable = ['service', 'name', 'phone', 'email', 'wanted_on', 'wanted_time', 'details', 'ip_hash'];

    protected function casts(): array
    {
        return ['wanted_on' => 'date', 'read_at' => 'datetime', 'status_changed_at' => 'datetime'];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }
}
