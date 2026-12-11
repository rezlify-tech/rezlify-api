<?php

namespace App\Support;

use App\Models\Site;
use Carbon\CarbonImmutable;
use DomainException;

/**
 * When a shop takes orders, and the least it will take. Times are Nigerian time. Money is in kobo.
 *
 * A site that never set anything is always open with no minimum, as before. With opening hours on, each day has
 * one window; a window that ends at or before its start runs past midnight. "Paused" closes the shop whatever
 * the hours say, for a busy night or a missing cook.
 */
class SiteKitchen
{
    public const TZ = 'Africa/Lagos';

    public const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    private const NAMES = ['mon' => 'Monday', 'tue' => 'Tuesday', 'wed' => 'Wednesday', 'thu' => 'Thursday', 'fri' => 'Friday', 'sat' => 'Saturday', 'sun' => 'Sunday'];

    /** ₦5,000,000 in kobo: catches a slipped zero. */
    public const MAX_MINIMUM = 500_000_000;

    /** @return array{hours_on: bool, days: array<string, array{open: bool, from: string, to: string}>, paused: bool, paused_message: string, minimum: ?int} */
    public static function for(Site $site): array
    {
        $raw = is_array($site->kitchen) ? $site->kitchen : [];
        $days = [];
        foreach (self::DAYS as $key) {
            $d = is_array($raw['days'][$key] ?? null) ? $raw['days'][$key] : [];
            $days[$key] = [
                'open' => (bool) ($d['open'] ?? false),
                'from' => self::time($d['from'] ?? null, '09:00'),
                'to' => self::time($d['to'] ?? null, '21:00'),
            ];
        }

        return [
            'hours_on' => (bool) ($raw['hours_on'] ?? false),
            'days' => $days,
            'paused' => (bool) ($raw['paused'] ?? false),
            'paused_message' => (string) ($raw['paused_message'] ?? ''),
            'minimum' => isset($raw['minimum']) && (int) $raw['minimum'] > 0 ? (int) $raw['minimum'] : null,
        ];
    }

    /**
     * What a customer sees now.
     *
     * @return array{open: bool, reason: ?string, message: ?string, opens: ?string, minimum: ?int}
     */
    public static function status(Site $site, ?CarbonImmutable $at = null): array
    {
        $rules = self::for($site);
        $now = ($at ?? now()->toImmutable())->setTimezone(self::TZ);
        $minimum = $rules['minimum'];

        if ($rules['paused']) {
            $msg = trim($rules['paused_message']) !== '' ? trim($rules['paused_message']) : 'We are not taking orders right now. Please check back soon.';

            return ['open' => false, 'reason' => 'paused', 'message' => $msg, 'opens' => null, 'minimum' => $minimum];
        }

        if (! $rules['hours_on'] || self::isOpen($rules['days'], $now)) {
            return ['open' => true, 'reason' => null, 'message' => null, 'opens' => null, 'minimum' => $minimum];
        }

        $next = self::nextOpening($rules['days'], $now);

        return [
            'open' => false,
            'reason' => 'hours',
            'message' => $next ? "We are closed right now. We open {$next}." : 'We are closed right now.',
            'opens' => $next,
            'minimum' => $minimum,
        ];
    }

    /** @throws DomainException with a message the customer can read */
    public static function assertCanOrder(Site $site, int $subtotal): void
    {
        $status = self::status($site);
        if (! $status['open']) {
            throw new DomainException($status['message'].' Your basket is saved.');
        }

        if ($status['minimum'] !== null && $subtotal < $status['minimum']) {
            throw new DomainException('The minimum order is ₦'.number_format($status['minimum'] / 100).'. Add ₦'.number_format(($status['minimum'] - $subtotal) / 100).' more.');
        }
    }

    /** Valid, trimmed settings to store. The caller has already validated the shape. */
    public static function clean(array $data): array
    {
        $days = [];
        foreach (self::DAYS as $key) {
            $d = $data['days'][$key] ?? [];
            $days[$key] = [
                'open' => (bool) ($d['open'] ?? false),
                'from' => self::time($d['from'] ?? null, '09:00'),
                'to' => self::time($d['to'] ?? null, '21:00'),
            ];
        }

        return [
            'hours_on' => (bool) ($data['hours_on'] ?? false),
            'days' => $days,
            'paused' => (bool) ($data['paused'] ?? false),
            'paused_message' => trim((string) ($data['paused_message'] ?? '')),
            'minimum' => ! empty($data['minimum']) ? (int) $data['minimum'] : null,
        ];
    }

    private static function time(mixed $value, string $fallback): string
    {
        return is_string($value) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) ? $value : $fallback;
    }

    private static function minutes(string $hhmm): int
    {
        return (int) substr($hhmm, 0, 2) * 60 + (int) substr($hhmm, 3, 2);
    }

    /** @param array<string, array{open: bool, from: string, to: string}> $days */
    private static function isOpen(array $days, CarbonImmutable $now): bool
    {
        $minute = $now->hour * 60 + $now->minute;
        $today = self::DAYS[$now->dayOfWeekIso - 1];
        $yesterday = self::DAYS[($now->dayOfWeekIso + 5) % 7];

        $d = $days[$today];
        if ($d['open']) {
            [$from, $to] = [self::minutes($d['from']), self::minutes($d['to'])];
            if ($to > $from ? ($minute >= $from && $minute < $to) : $minute >= $from) {
                return true;
            }
        }

        // Yesterday's window that runs past midnight.
        $y = $days[$yesterday];
        if ($y['open']) {
            [$from, $to] = [self::minutes($y['from']), self::minutes($y['to'])];
            if ($to <= $from && $minute < $to) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, array{open: bool, from: string, to: string}> $days */
    private static function nextOpening(array $days, CarbonImmutable $now): ?string
    {
        $minute = $now->hour * 60 + $now->minute;
        for ($offset = 0; $offset <= 7; $offset++) {
            $date = $now->addDays($offset);
            $key = self::DAYS[$date->dayOfWeekIso - 1];
            $d = $days[$key];
            if (! $d['open']) {
                continue;
            }
            if ($offset === 0 && self::minutes($d['from']) <= $minute) {
                continue;
            }

            $time = CarbonImmutable::createFromFormat('H:i', $d['from'], self::TZ)->format('g:ia');
            $day = $offset === 0 ? 'today' : ($offset === 1 ? 'tomorrow' : 'on '.self::NAMES[$key]);

            return "{$day} at {$time}";
        }

        return null;
    }
}
