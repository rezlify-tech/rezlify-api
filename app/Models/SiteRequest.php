<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A request for a custom website ("Talk to our experts"), followed up by our team. */
class SiteRequest extends Model
{
    public const NEEDS = [
        'store' => 'Online store with payments',
        'booking' => 'Bookings and appointments',
        'portfolio' => 'Portfolio or showcase',
        'company' => 'Company website',
        'blog' => 'Blog or news',
        'members' => 'Member accounts or logins',
        'app' => 'Mobile app',
        'domain' => 'Domain and business email',
        'redesign' => 'Redesign of an existing site',
        'other' => 'Something else',
    ];

    public const BUDGETS = [
        'under_100k' => 'Under ₦100,000',
        '100k_300k' => '₦100,000 – ₦300,000',
        '300k_700k' => '₦300,000 – ₦700,000',
        '700k_1500k' => '₦700,000 – ₦1.5 million',
        'over_1500k' => 'Over ₦1.5 million',
        'unsure' => 'Not sure yet',
    ];

    public const TIMELINES = [
        'asap' => 'As soon as possible',
        '2_weeks' => 'Within 2 weeks',
        '1_month' => 'Within a month',
        '3_months' => 'Within 3 months',
        'flexible' => 'Flexible',
    ];

    public const CONTACT_BY = ['whatsapp' => 'WhatsApp', 'call' => 'Phone call', 'email' => 'Email'];

    public const STATUSES = ['new' => 'New', 'contacted' => 'Contacted', 'quoted' => 'Quoted', 'won' => 'Won', 'lost' => 'Lost'];

    protected $fillable = ['name', 'email', 'phone', 'business_name', 'needs', 'budget', 'timeline', 'details', 'contact_by'];

    protected $attributes = ['status' => 'new', 'contact_by' => 'whatsapp', 'notes' => null, 'details' => null, 'phone' => null, 'business_name' => null];

    protected function casts(): array
    {
        return ['needs' => 'array', 'status_changed_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }

    /** RZC-000042: the reference the team and the customer use. */
    public function reference(): string
    {
        return 'RZC-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }

    /** @return list<string> */
    public function needLabels(): array
    {
        return array_values(array_map(fn ($k) => self::NEEDS[$k] ?? $k, $this->needs ?? []));
    }

    public function present(bool $forStaff = false): array
    {
        $data = [
            'id' => $this->id,
            'reference' => $this->reference(),
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'businessName' => $this->business_name,
            'needs' => $this->needs,
            'needLabels' => $this->needLabels(),
            'budget' => $this->budget,
            'budgetLabel' => self::BUDGETS[$this->budget] ?? $this->budget,
            'timeline' => $this->timeline,
            'timelineLabel' => self::TIMELINES[$this->timeline] ?? $this->timeline,
            'details' => $this->details,
            'contactBy' => $this->contact_by,
            'status' => $this->status,
            'createdAt' => $this->created_at?->toIso8601String(),
            'staff' => $forStaff ? [
                'notes' => $this->notes,
                'statusChangedAt' => $this->status_changed_at?->toIso8601String(),
                'handledBy' => $this->handled_by ? ['id' => $this->handler?->id, 'name' => $this->handler?->name] : null,
                'user' => $this->user_id ? ['id' => $this->user?->id, 'name' => $this->user?->name] : null,
                'shop' => $this->shop_id ? ['id' => $this->shop?->id, 'name' => $this->shop?->name, 'slug' => $this->shop?->slug] : null,
            ] : null,
        ];
        if (! $forStaff) {
            unset($data['staff']);
        }

        return $data;
    }
}
