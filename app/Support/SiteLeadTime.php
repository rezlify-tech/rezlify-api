<?php

namespace App\Support;

use App\Models\SiteBasket;
use Carbon\CarbonImmutable;
use DomainException;

/**
 * Made-to-order items need notice: a custom cake may need 2 days. The customer picks the date they need the order,
 * and it can't be sooner than the longest notice of anything in the basket. Dates are Nigerian dates.
 */
class SiteLeadTime
{
    public const MAX_DAYS_AHEAD = 120;

    public static function today(): CarbonImmutable
    {
        return now()->toImmutable()->setTimezone(SiteKitchen::TZ)->startOfDay();
    }

    /** The first date an order with this much notice can be wanted for, as Y-m-d. */
    public static function earliest(int $leadDays): string
    {
        return self::today()->addDays(max(0, $leadDays))->toDateString();
    }

    /** The longest notice in the basket, and the names of the items that need any. */
    public static function forBasket(SiteBasket $basket): array
    {
        $days = 0;
        $names = [];
        foreach ($basket->items()->with('product')->get() as $line) {
            $lead = (int) ($line->product?->lead_days ?? 0);
            if ($lead > 0) {
                $names[] = $line->product->name;
                $days = max($days, $lead);
            }
        }

        return ['days' => $days, 'names' => array_values(array_unique($names))];
    }

    /**
     * The date to keep on the order, or null for "as soon as it is ready".
     *
     * @throws DomainException with a message the customer can read
     */
    public static function check(?string $date, int $leadDays, array $names = []): ?string
    {
        $date = $date !== null && trim($date) !== '' ? trim($date) : null;
        if ($date === null) {
            if ($leadDays > 0) {
                throw new DomainException('Choose the date you need it.');
            }

            return null;
        }

        try {
            $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? CarbonImmutable::createFromFormat('!Y-m-d', $date, SiteKitchen::TZ) : null;
        } catch (\Throwable) {
            $day = null;
        }
        if (! $day || $day->toDateString() !== $date) {
            throw new DomainException('Choose a date from the calendar.');
        }

        $earliest = CarbonImmutable::createFromFormat('!Y-m-d', self::earliest($leadDays), SiteKitchen::TZ);
        if ($day->lt($earliest)) {
            $what = $leadDays > 0 && $names !== [] ? implode(' and ', array_slice($names, 0, 2)).($leadDays === 1 ? ' needs 1 day' : " needs {$leadDays} days").' notice. ' : '';

            throw new DomainException($what.'The earliest date is '.$earliest->format('D j M').'.');
        }

        if ($day->gt(self::today()->addDays(self::MAX_DAYS_AHEAD))) {
            throw new DomainException('We can only take orders up to '.self::MAX_DAYS_AHEAD.' days ahead.');
        }

        return $date;
    }
}
