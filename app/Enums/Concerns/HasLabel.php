<?php

namespace App\Enums\Concerns;

trait HasLabel
{
    public function label(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
