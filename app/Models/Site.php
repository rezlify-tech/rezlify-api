<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A business webpage (name.rezlify.com).
 *   draft → submitted for review → approved (published) → paid → live
 * Every later change is submitted and checked too; the approved version stays live meanwhile.
 * Products, services, packages, portfolio and reviews always come live from Rezlify.
 */
class Site extends Model
{
    use HasUlids;

    public const REVIEW_NONE = 'none';

    public const REVIEW_PENDING = 'in_review';

    public const REVIEW_REJECTED = 'rejected';

    protected $fillable = ['draft'];

    protected function casts(): array
    {
        return [
            'draft' => 'array',
            'submitted' => 'array',
            'published' => 'array',
            'name_held_until' => 'datetime',
            'previous_name_until' => 'datetime',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'published_at' => 'datetime',
            'paid_until' => 'date',
            'reminded_at' => 'datetime',
            'preview_expires_at' => 'datetime',
            'review_token_expires_at' => 'datetime',
            'domain_verified_at' => 'datetime',
            'suspended_at' => 'datetime',
        ];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SitePayment::class)->latest('id');
    }

    public function pendingPayment(): HasOne
    {
        return $this->hasOne(SitePayment::class)->where('status', SitePayment::REQUESTED)->latestOfMany();
    }

    /** Paid through today (Lagos). */
    public function isPaid(): bool
    {
        return $this->paid_until !== null && $this->paid_until->toDateString() >= now('Africa/Lagos')->toDateString();
    }

    /** Anyone can see it: approved, paid, not suspended, and the business itself is live. */
    public function isLive(): bool
    {
        return $this->published !== null && $this->isPaid() && $this->suspended_at === null && $this->name !== null
            && (bool) $this->shop?->isLive();
    }

    /** The owner's overall state, for the builder and the admin list. */
    public function state(): string
    {
        return match (true) {
            $this->suspended_at !== null => 'suspended',
            $this->isLive() => $this->review_status === self::REVIEW_PENDING ? 'live_changes_in_review' : 'live',
            $this->review_status === self::REVIEW_PENDING => 'in_review',
            $this->review_status === self::REVIEW_REJECTED && $this->published === null => 'changes_needed',
            $this->published !== null && $this->paid_until === null => 'approved_awaiting_payment',
            $this->published !== null => 'expired',
            default => 'draft',
        };
    }

    /** The draft has changes nobody has submitted yet. */
    public function hasUnsubmittedChanges(): bool
    {
        $compare = $this->review_status === self::REVIEW_PENDING ? $this->submitted : $this->published;

        return $compare === null || $this->draft != $compare;
    }

    public function previewIsValid(?string $token): bool
    {
        return $token !== null && $this->preview_token !== null && hash_equals($this->preview_token, $token)
            && $this->preview_expires_at?->isFuture();
    }

    /** A staff review link: shows the version waiting for review (or the live one when nothing is waiting). */
    public function reviewLinkIsValid(?string $token): bool
    {
        return $token !== null && $this->review_token !== null && hash_equals($this->review_token, $token)
            && $this->review_token_expires_at?->isFuture();
    }

    /** RZW-000123: what they put on the transfer so our team can find it. */
    public function paymentReference(): string
    {
        return 'RZW-'.str_pad((string) $this->shop_id, 6, '0', STR_PAD_LEFT);
    }

    public function url(?string $name = null): string
    {
        return 'https://'.($name ?? $this->name).'.'.config('rezlify.sites_domain');
    }

    /** Paid up and approved, ending soon: reminders. */
    public function scopeEndingBy(Builder $q, string $date): Builder
    {
        return $q->whereNotNull('published_at')->whereNotNull('paid_until')->where('paid_until', '<=', $date);
    }
}
