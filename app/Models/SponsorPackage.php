<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** "Sponsor for 7 days at ₦2,000". price is in kobo. */
class SponsorPackage extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['days' => 'integer', 'price' => 'integer', 'is_active' => 'boolean'];
    }

    /** @return array{id:int,days:int,price:int,active:bool} price in naira */
    public function row(): array
    {
        return ['id' => $this->id, 'days' => $this->days, 'price' => intdiv($this->price, 100), 'active' => $this->is_active];
    }
}
