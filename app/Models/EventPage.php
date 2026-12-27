<?php

namespace App\Models;

use App\Support\AppSettings;
use App\Support\ImageStore;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EventPage extends Model
{
    use HasUlids;

    public const KINDS = ['event', 'form', 'flyer'];

    public const DESIGNS = ['poster', 'editorial', 'photo', 'night', 'ticket'];

    protected $fillable = [
        'is_online', 'join_url', 'thanks_message', 'redirect_url', 'redirect_label', 'kind', 'title', 'sender_name', 'reply_to', 'short_code', 'group_fields', 'max_per_booking', 'contact_phone', 'subtitle', 'description', 'venue', 'city', 'starts_at', 'ends_at', 'closes_at',
        'capacity', 'design', 'theme', 'questions', 'status', 'flyer_on', 'flyer_when', 'flyer_config', 'send_email', 'one_per_person', 'refunds', 'refund_days', 'live_tickets',
    ];

    protected $attributes = ['kind' => 'event', 'design' => 'photo', 'status' => 'draft', 'registrations_count' => 0, 'flyer_on' => false, 'flyer_when' => 'after', 'flyers_made' => 0, 'send_email' => true, 'one_per_person' => false, 'refunds' => false, 'refund_days' => 3, 'live_tickets' => false];

    protected function casts(): array
    {
        return [
            'theme' => 'array',
            'group_fields' => 'array',
            'questions' => 'array',
            'flyer_on' => 'boolean',
            'send_email' => 'boolean',
            'one_per_person' => 'boolean',
            'refunds' => 'boolean',
            'live_tickets' => 'boolean',
            'refund_days' => 'integer',
            'refunded_all_at' => 'datetime',
            'is_online' => 'boolean',
            'flyer_config' => 'array',
            'flyers_made' => 'integer',
            'flyer_clean_at' => 'datetime',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'closes_at' => 'datetime',
            'suspended_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(EventTicketType::class)->orderBy('position')->orderBy('id');
    }

    public function registrations(): HasMany
    {
        return $this->hasMany(EventRegistration::class);
    }

    public function seatsLeft(): ?int
    {
        return $this->capacity === null ? null : max(0, $this->capacity - $this->registrations_count);
    }

    /** Why nobody can register right now, or null when they can. */
    public function closedReason(): ?string
    {
        if ($this->status !== 'open') {
            return 'Registration is closed.';
        }
        if ($this->closes_at?->isPast() || $this->ends_at?->isPast()) {
            return 'Registration has ended.';
        }
        // A paid event whose day has gone takes no more money, even with no end time given.
        if ($this->kind === 'event' && $this->ends_at === null && $this->starts_at?->copy()->endOfDay()->isPast() && $this->loadMissing('tickets')->tickets->contains(fn ($t) => $t->price_naira > 0)) {
            return 'Registration has ended.';
        }
        if ($this->seatsLeft() === 0) {
            return 'All places have been taken.';
        }

        return null;
    }

    private function flyerData(): array
    {
        return ['art_url' => ImageStore::url($this->flyer_path), 'config' => $this->flyer_config, 'clean' => $this->flyer_clean_at !== null];
    }

    /** Has someone with this email or phone number already got in? */
    public function alreadyHas(?string $email, ?string $phone): bool
    {
        if (! $email && ! $phone) {
            return false;
        }

        return $this->registrations()->whereNull('cancelled_at')->where(function ($q) use ($email, $phone) {
            if ($email) {
                $q->orWhere('email', $email);
            }
            if ($phone) {
                $q->orWhere('phone', $phone);
            }
        })->exists();
    }

    /** Past its day, or closed to new people for good: a website stops showing it. A full event is not over. */
    public function isOver(): bool
    {
        $end = $this->ends_at ?? $this->starts_at?->copy()->endOfDay();

        return (bool) ($this->closes_at?->isPast() || $end?->isPast());
    }

    /** Stopped by our team, or its owner's account is: nothing on it works and no money leaves. */
    public function isStopped(): bool
    {
        return $this->suspended_at !== null || ! $this->user()->where('status', \App\Enums\UserStatus::Active->value)->exists();
    }

    public function scopeLive(\Illuminate\Database\Eloquent\Builder $query): void
    {
        $query->whereNull('suspended_at')->whereHas('user', fn ($u) => $u->where('status', \App\Enums\UserStatus::Active->value));
    }

    /** What anyone with the link may see. */
    public function publicData(): array
    {
        return [
            'slug' => $this->slug,
            'kind' => $this->kind,
            'title' => $this->title,
            'short_code' => $this->short_code,
            'subtitle' => $this->subtitle,
            'contact_phone' => $this->contact_phone,
            'max_per_booking' => (int) ($this->max_per_booking ?? 1),
            'group_fields' => $this->groupFields(),
            'is_online' => (bool) $this->is_online,
            'description' => $this->description,
            'venue' => $this->venue,
            'city' => $this->city,
            'starts_at' => $this->starts_at?->toIso8601String(),
            'ends_at' => $this->ends_at?->toIso8601String(),
            'design' => $this->design,
            'theme' => $this->theme,
            'banner_url' => ImageStore::url($this->banner_path),
            'logo_url' => ImageStore::url($this->logo_path),
            'questions' => $this->questions ?? [],
            'tickets' => $this->tickets->map(fn (EventTicketType $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'price_naira' => $t->price_naira,
                'sold_out' => $t->capacity !== null && $t->registrations_count >= $t->capacity,
                'seating' => $t->seating,
                'table_size' => $t->wholeTable() ? (int) $t->seat_plan['per_table'] : null,
            ])->values()->all(),
            'registered' => $this->registrations_count,
            'seats_left' => $this->seatsLeft(),
            'closed_reason' => $this->closedReason(),
            'flyer' => $this->flyer_on ? $this->flyerData() : null,
            'flyer_when' => $this->flyer_when,
            'send_email' => $this->send_email,
            'one_per_person' => $this->one_per_person,
            'refunds' => $this->refunds ? ['days' => (int) $this->refund_days] : null,
            'live_tickets' => (bool) $this->live_tickets,
        ];
    }

    /** What is asked about each extra person, with the usual answers for anything not chosen. */
    public function groupFields(): array
    {
        return array_merge(['email' => 'optional', 'phone' => 'optional', 'questions' => false], $this->group_fields ?? []);
    }

    /** What the organiser sees. */
    public function ownerData(): array
    {
        // An editor on the owner's team changes the page. The door link and the money are not theirs to see.
        $editor = \App\Support\Team::acting() === 'editor';

        $data = array_merge($this->publicData(), [
            'id' => $this->id,
            'status' => $this->status,
            'capacity' => $this->capacity,
            'closes_at' => $this->closes_at?->toIso8601String(),
            'suspended' => $this->suspended_at !== null,
            'join_url' => $this->join_url,
            'sender_name' => $this->sender_name,
            'reply_to' => $this->reply_to,
            'thanks_message' => $this->thanks_message,
            'door_token' => $this->door_token,
            'redirect_url' => $this->redirect_url,
            'redirect_label' => $this->redirect_label,
            'money' => [
                'refunds_waiting' => (int) EventOrder::query()->where('event_page_id', $this->id)->where('status', EventOrder::PAID)->whereNotNull('refund_requested_at')->whereNull('refund_declined_at')->count(),
                'refundable' => (int) EventOrder::query()->where('event_page_id', $this->id)->where('status', EventOrder::PAID)
                    ->where(fn ($q) => $q->whereNull('event_payout_id')->orWhereHas('payout', fn ($p) => $p->where('status', EventPayout::FAILED)))->count(),
                'fee_percent' => (float) AppSettings::get('event_ticket_fee_percent'),
                'fee_payer' => AppSettings::get('event_ticket_fee_payer'),
                'release_when' => AppSettings::get('event_release_when'),
                'release_hours' => (int) AppSettings::get('event_release_hours'),
                'sold' => (int) EventOrder::query()->where('event_page_id', $this->id)->where('status', EventOrder::PAID)->sum('quantity'),
                'earned' => (int) EventOrder::query()->where('event_page_id', $this->id)->where('status', EventOrder::PAID)->sum('organiser_amount'),
                'has_bank_account' => (bool) $this->user()->first()?->defaultPayoutAccount()->exists(),
            ],
            'flyer' => $this->flyerData(),
            'flyer_on' => $this->flyer_on,
            'flyers_made' => $this->flyers_made,
            'flyer_mark_price' => \App\Services\Payments\FlyerMarkPayments::price(),
            'tickets' => $this->tickets->map(fn (EventTicketType $t) => $t->only(['id', 'name', 'price_naira', 'capacity', 'registrations_count', 'seating', 'seat_plan']))->values()->all(),
            'created_at' => $this->created_at?->toIso8601String(),
        ]);

        if ($editor) {
            $data['door_token'] = null;
            $data['money'] = array_merge($data['money'], ['refunds_waiting' => 0, 'refundable' => 0, 'sold' => 0, 'earned' => 0, 'has_bank_account' => true]);
        }

        return $data;
    }
}
