<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A town or area people choose for ads, profiles and businesses (Akure, Ikeja, Wuse…).
 * Rankings run per town, per state and for all of Nigeria. Latitude/longitude is the
 * town's centre when we know it (for "near you" later); some areas don't have one yet.
 *
 * Towns people add themselves ("My town isn't listed") start as pending: they can be
 * used right away but only show in the public list once staff approve them.
 */
class City extends Model
{
    public const APPROVED = 'approved';

    public const PENDING = 'pending';

    /** How many towns one person can have waiting for review at once. */
    public const MAX_PENDING_PER_PERSON = 5;

    public $timestamps = false;

    protected $fillable = ['state_id', 'name', 'slug', 'latitude', 'longitude', 'status', 'added_by', 'created_at'];

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'created_at' => 'datetime',
        ];
    }

    public function state(): BelongsTo
    {
        return $this->belongsTo(State::class);
    }

    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by');
    }

    public function scopeApproved(Builder $query): void
    {
        $query->where('status', self::APPROVED);
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }

    /** Short forms that stay in capitals ("Old GRA", "Kubwa FHA"). */
    private const KEEP_CAPITALS = ['GRA', 'FHA', 'VGC', 'VI', 'CBD', 'LGA', 'UI', 'OAU', 'UNN', 'FUTA', 'UNILAG'];

    /**
     * Tidies what people type: "  akungba   akoko " → "Akungba Akoko", "oke ARO" → "Oke Aro",
     * "ile-oluji" → "Ile-Oluji", "old gra" → "Old GRA", "jama'are" → "Jama'are".
     */
    public static function tidyName(string $name): string
    {
        $name = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));

        $name = (string) preg_replace_callback(
            '/(^|[\s\-])(\p{L})/u',
            fn ($m) => $m[1].mb_strtoupper($m[2]),
            $name,
        );

        return (string) preg_replace_callback(
            '/\b('.implode('|', self::KEEP_CAPITALS).')\b/iu',
            fn ($m) => mb_strtoupper($m[1]),
            $name,
        );
    }

    public static function slugFor(string $name): string
    {
        return Str::slug($name);
    }
}
