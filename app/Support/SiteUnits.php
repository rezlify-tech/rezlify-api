<?php

namespace App\Support;

/**
 * What a product is sold by. The unit sets the least a customer can buy and the step between amounts
 * (1 for pieces, 0.5 for kilograms, 100 for grams), so a basket never holds "0.3 shoes".
 */
class SiteUnits
{
    /** key => [label, plural label, smallest amount, step] */
    public const UNITS = [
        'piece' => ['piece', 'pieces', 1, 1],
        'pair' => ['pair', 'pairs', 1, 1],
        'pack' => ['pack', 'packs', 1, 1],
        'dozen' => ['dozen', 'dozens', 1, 1],
        'carton' => ['carton', 'cartons', 1, 1],
        'bag' => ['bag', 'bags', 1, 1],
        'bottle' => ['bottle', 'bottles', 1, 1],
        'portion' => ['portion', 'portions', 1, 1],
        'plate' => ['plate', 'plates', 1, 1],
        'kg' => ['kg', 'kg', 0.5, 0.5],
        'g' => ['g', 'g', 100, 50],
        'litre' => ['litre', 'litres', 0.5, 0.5],
        'ml' => ['ml', 'ml', 250, 250],
        'metre' => ['metre', 'metres', 0.5, 0.5],
        'yard' => ['yard', 'yards', 1, 1],
        'hour' => ['hour', 'hours', 1, 1],
        'session' => ['session', 'sessions', 1, 1],
    ];

    public static function exists(string $unit): bool
    {
        return isset(self::UNITS[$unit]);
    }

    /** The least and the step a new product of this unit starts with. */
    public static function defaults(string $unit): array
    {
        [, , $minimum, $step] = self::UNITS[$unit] ?? self::UNITS['piece'];

        return ['min_quantity' => $minimum, 'quantity_step' => $step];
    }

    /** "2 kg", "1 piece", "3 plates". */
    public static function label(string $unit, float $quantity): string
    {
        [$singular, $plural] = self::UNITS[$unit] ?? self::UNITS['piece'];
        $shown = rtrim(rtrim(number_format($quantity, 3, '.', ''), '0'), '.');

        return $shown.' '.($quantity == 1.0 ? $singular : $plural);
    }

    /** All units for the editor's drop-down. */
    public static function options(): array
    {
        return collect(self::UNITS)->map(fn (array $unit, string $key) => [
            'key' => $key,
            'label' => $unit[0],
            'min_quantity' => $unit[2],
            'quantity_step' => $unit[3],
        ])->values()->all();
    }
}
