<?php

namespace App\Support;

use App\Models\SiteProduct;
use App\Models\SiteProductChoice;
use App\Models\SiteProductChoiceGroup;
use DomainException;

/**
 * Checks what a customer picked against what the owner set up, and works out the price. The browser only says which
 * choices were picked; the price always comes from here.
 */
class SiteChoices
{
    public const MAX_NOTE = 200;

    /**
     * @param  array<int, int|string>  $ids  the picked choice ids, any order
     * @return array{ids: int[], delta: int, picks: array<int, array{group: string, name: string, delta: int}>}
     *
     * @throws DomainException with a message the customer can read
     */
    public static function resolve(SiteProduct $product, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        $groups = $product->choiceGroups()->with('choices')->get();
        $known = $groups->flatMap(fn (SiteProductChoiceGroup $group) => $group->choices->map(fn (SiteProductChoice $choice) => [$choice, $group]));

        $picked = [];
        foreach ($ids as $id) {
            $pair = $known->first(fn (array $pair) => $pair[0]->id === $id);
            if (! $pair) {
                throw new DomainException('One of your choices is not available. Please pick again.');
            }
            if (! $pair[0]->is_available) {
                throw new DomainException($pair[0]->name.' is sold out today.');
            }
            $picked[] = $pair;
        }

        $delta = 0;
        $picks = [];
        foreach ($groups as $group) {
            $mine = array_values(array_filter($picked, fn (array $pair) => $pair[1]->id === $group->id));
            $count = count($mine);

            if ($count < $group->least()) {
                throw new DomainException($group->least() > 1 ? 'Pick at least '.$group->least().' for '.$group->name.'.' : 'Please choose '.$group->name.'.');
            }
            if ($group->most() !== null && $count > $group->most()) {
                throw new DomainException($group->most() === 1 ? 'Pick only one for '.$group->name.'.' : 'Pick up to '.$group->most().' for '.$group->name.'.');
            }

            foreach ($mine as [$choice]) {
                $delta += $choice->price_delta;
                $picks[] = ['group' => $group->name, 'name' => $choice->name, 'delta' => $choice->price_delta];
            }
        }

        return ['ids' => $ids, 'delta' => $delta, 'picks' => $picks];
    }

    /** The price of one unit with these picks, never below zero. */
    public static function unitPrice(int $base, int $delta): int
    {
        return max(0, $base + $delta);
    }

    public static function cleanNote(?string $note): ?string
    {
        $note = trim((string) $note);

        return $note === '' ? null : mb_substr($note, 0, self::MAX_NOTE);
    }
}
