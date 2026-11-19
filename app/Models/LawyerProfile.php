<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A lawyer's listing on their business page. Checked by our team (enrolment number and
 * call-to-bar certificate), then shown in the Lawyers directory while the paid period lasts.
 */
class LawyerProfile extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    /** Areas of practice lawyers pick from (up to 6). Shown as plain facts, never as claims. */
    public const PRACTICE_AREAS = [
        'Corporate and commercial',
        'Contracts and agreements',
        'Property and land',
        'Family and divorce',
        'Wills and estates',
        'Employment and labour',
        'Litigation and disputes',
        'Criminal defence',
        'Debt recovery',
        'Banking and finance',
        'Tax',
        'Intellectual property',
        'Technology and data protection',
        'Immigration',
        'Human rights',
        'Energy, oil and gas',
        'Maritime',
        'NGOs and charities',
    ];

    public const LANGUAGES = ['English', 'Pidgin', 'Yoruba', 'Igbo', 'Hausa', 'French', 'Arabic'];

    public const CONSULTS = ['in_person', 'online'];

    protected $fillable = ['enrolment_number', 'call_year', 'nba_branch', 'firm', 'practice_areas', 'languages', 'consults', 'contact_phone', 'contact_email'];

    protected $attributes = ['firm' => null, 'languages' => null, 'contact_phone' => null, 'contact_email' => null, 'status' => self::PENDING, 'reason' => null, 'listed_until' => null, 'reminded_at' => null];

    protected function casts(): array
    {
        return [
            'call_year' => 'integer',
            'practice_areas' => 'array',
            'languages' => 'array',
            'consults' => 'array',
            'reviewed_at' => 'datetime',
            'listed_until' => 'date',
            'reminded_at' => 'datetime',
        ];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(LawyerPayment::class)->latest('id');
    }

    public function pendingPayment(): HasOne
    {
        return $this->hasOne(LawyerPayment::class)->ofMany(['id' => 'max'], fn ($q) => $q->where('status', LawyerPayment::REQUESTED));
    }

    /** Checked, paid for, and the business page is live: in the directory. */
    public function scopeListed(Builder $query): Builder
    {
        return $query->where('status', self::APPROVED)
            ->whereDate('listed_until', '>=', now('Africa/Lagos')->toDateString())
            ->whereHas('shop', fn ($s) => $s->live());
    }

    public function isListed(): bool
    {
        return $this->status === self::APPROVED
            && $this->listed_until !== null
            && $this->listed_until->gte(now('Africa/Lagos')->startOfDay())
            && (bool) $this->shop?->isLive();
    }

    /** What lawyers put on their transfer so we can match it. */
    public function paymentReference(): string
    {
        return 'RZL-LAW-'.str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }
}
