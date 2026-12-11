<?php

namespace App\Support;

/** The times of day a customer can pick for a delivery. */
class SiteDeliverySlots
{
    public const SLOTS = [
        'morning' => 'Morning',
        'afternoon' => 'Afternoon',
        'evening' => 'Evening',
    ];

    public const KEYS = ['morning', 'afternoon', 'evening'];

    public static function label(?string $key): ?string
    {
        return $key ? (self::SLOTS[$key] ?? null) : null;
    }
}
