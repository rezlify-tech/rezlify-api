<?php

namespace App\Support;

use App\Models\SiteProduct;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** All of one account's products, on a website or not. Stands where a website does in the product screens. */
class ProductLibrary
{
    public function __construct(private readonly User $user) {}

    public function userId(): string
    {
        return (string) $this->user->id;
    }

    public function products(): HasMany
    {
        return $this->user->hasMany(SiteProduct::class)->orderBy('position');
    }

    /** A website notes when it last changed; the list has nothing to note. */
    public function touch(): void {}
}
