<?php

namespace App\Support;

use App\Models\Site;
use DomainException;

/**
 * A website's delivery rules, and the fee they give for an order. Money is in kobo.
 *
 * A site that never set anything delivers with no fee, as before. With areas, the customer picks one;
 * "other" is offered only when a flat fee is set, and uses it. With no areas, the flat fee applies everywhere.
 */
class SiteDelivery
{
    public const OTHER = 'other';

    public const MAX_AREAS = 20;

    /** ₦500,000 in kobo: far above any real delivery fee, low enough to catch a slipped zero. */
    public const MAX_FEE = 50_000_000;

    /** @return array{enabled: bool, flat_fee: ?int, areas: array<int, array{name: string, fee: int}>, fee_pay: string, eta: string} */
    public static function for(Site $site): array
    {
        $raw = is_array($site->delivery) ? $site->delivery : [];

        return [
            'enabled' => (bool) ($raw['enabled'] ?? true),
            'flat_fee' => isset($raw['flat_fee']) ? max(0, (int) $raw['flat_fee']) : null,
            'areas' => self::areas($raw['areas'] ?? []),
            'fee_pay' => ($raw['fee_pay'] ?? 'online') === 'rider' ? 'rider' : 'online',
            'eta' => (string) ($raw['eta'] ?? ''),
        ];
    }

    /**
     * The fee and the area name to keep on the order.
     *
     * @return array{fee: int, area: ?string, online: bool, eta: ?string}
     *
     * @throws DomainException with a message the customer can read
     */
    public static function quote(Site $site, ?string $area): array
    {
        $rules = self::for($site);
        if (! $rules['enabled']) {
            throw new DomainException('This shop does not deliver. Please choose pickup.');
        }

        $fee = (int) ($rules['flat_fee'] ?? 0);
        $name = null;

        if ($rules['areas'] !== []) {
            $area = trim((string) $area);
            $match = null;
            foreach ($rules['areas'] as $candidate) {
                if (mb_strtolower($candidate['name']) === mb_strtolower($area)) {
                    $match = $candidate;
                    break;
                }
            }

            if ($match) {
                [$fee, $name] = [$match['fee'], $match['name']];
            } elseif ($area === self::OTHER && $rules['flat_fee'] !== null) {
                $name = 'Other area';
            } else {
                throw new DomainException('Choose where we are delivering to.');
            }
        }

        return [
            'fee' => $fee,
            'area' => $name,
            'online' => $fee > 0 && $rules['fee_pay'] === 'online',
            'eta' => $rules['eta'] !== '' ? $rules['eta'] : null,
        ];
    }

    /** @return array<int, array{name: string, fee: int}> */
    private static function areas(mixed $raw): array
    {
        $areas = [];
        foreach (is_array($raw) ? $raw : [] as $area) {
            if (is_array($area) && filled($area['name'] ?? null)) {
                $areas[] = ['name' => (string) $area['name'], 'fee' => max(0, (int) ($area['fee'] ?? 0))];
            }
        }

        return $areas;
    }
}
