<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One payment for more room in a client project. amount and fees are in kobo. */
class SiteGalleryPurchase extends Model
{
    public const PENDING = 'pending';
    public const PAID = 'paid';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['paid_at' => 'datetime', 'valid_until' => 'datetime', 'photos' => 'integer', 'months' => 'integer', 'amount' => 'integer', 'fees' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function gallery(): BelongsTo
    {
        return $this->belongsTo(SiteGallery::class, 'site_gallery_id');
    }
}
