<?php

namespace App\Support;

/**
 * Shoe and dress sizes in the systems Nigerians use. Each ad stores one value
 * (shoes: the plain number used in Nigeria, which is the EU scale; dresses: the UK number),
 * and we show the others next to it. Brands vary a little, so conversions are a guide.
 * Keep in sync with the website's src/lib/sizes.ts.
 */
class SizeChart
{
    /** stored value => [uk, us] */
    public const MEN_SHOES = [
        '39' => ['6', '7'], '40' => ['6.5', '7.5'], '41' => ['7.5', '8.5'], '42' => ['8', '9'], '43' => ['9', '10'],
        '44' => ['9.5', '10.5'], '45' => ['10.5', '11.5'], '46' => ['11', '12'], '47+' => ['12+', '13+'],
    ];

    public const WOMEN_SHOES = [
        '35' => ['2.5', '5'], '36' => ['3.5', '6'], '37' => ['4', '6.5'], '38' => ['5', '7.5'], '39' => ['6', '8.5'],
        '40' => ['6.5', '9'], '41' => ['7.5', '10'], '42' => ['8', '10.5'], '43+' => ['9+', '11.5+'],
    ];

    public const KIDS_SHOES = [
        '20' => ['4', '4.5'], '21' => ['5', '5.5'], '22' => ['5.5', '6'], '23' => ['6', '7'], '24' => ['7', '8'],
        '25' => ['8', '9'], '26' => ['8.5', '9.5'], '27' => ['9', '10'], '28' => ['10', '11'], '29' => ['11', '12'],
        '30' => ['11.5', '12.5'], '31' => ['12.5', '13'], '32' => ['13', '1Y'], '33' => ['1', '2Y'], '34' => ['2', '3Y'],
        '35' => ['2.5', '3.5Y'], '36' => ['3.5', '4.5Y'], '37' => ['4', '5Y'], '38' => ['5', '6Y'],
    ];

    /** stored UK dress size => [us, eu, letter] */
    public const WOMEN_CLOTHING = [
        '6' => ['2', '34', 'XS'], '8' => ['4', '36', 'S'], '10' => ['6', '38', 'M'], '12' => ['8', '40', 'L'],
        '14' => ['10', '42', 'XL'], '16' => ['12', '44', 'XXL'], '18' => ['14', '46', '3XL'], '20' => ['16', '48', '4XL'],
        '22+' => ['18+', '50+', '5XL+'],
    ];

    /** Which chart a category detail uses, if any. */
    public static function chartFor(string $categorySlug, string $key): ?string
    {
        return match ("{$categorySlug}.{$key}") {
            'mens-fashion.shoe_size' => 'men_shoes',
            'womens-fashion.shoe_size' => 'women_shoes',
            'kids-clothing-toys.shoe_size' => 'kids_shoes',
            'womens-fashion.size' => 'women_clothing',
            default => null,
        };
    }

    /** @return list<string> the stored values, for the category's option list */
    public static function values(string $chart): array
    {
        // PHP turns keys like '43' into the number 43, so turn them back into text
        // (stored answers are text, and the check compares them exactly).
        return array_map('strval', array_keys(self::table($chart)));
    }

    /** "43 (UK 9 · US 10)", "12 (US 8 · EU 40)" for the item page; the value itself if unknown. */
    public static function describe(string $chart, string $value): string
    {
        $row = self::table($chart)[$value] ?? null;
        if (! $row) {
            return $value;
        }

        return str_contains($chart, 'shoes')
            ? "{$value} (UK {$row[0]} · US {$row[1]})"
            : "{$value} (US {$row[0]} · EU {$row[1]} · {$row[2]})";
    }

    private static function table(string $chart): array
    {
        return match ($chart) {
            'men_shoes' => self::MEN_SHOES,
            'women_shoes' => self::WOMEN_SHOES,
            'kids_shoes' => self::KIDS_SHOES,
            'women_clothing' => self::WOMEN_CLOTHING,
            default => [],
        };
    }
}
