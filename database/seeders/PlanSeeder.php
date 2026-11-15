<?php

namespace Database\Seeders;

use App\Models\Plan;
use Illuminate\Database\Seeder;

/**
 * Shop subscription plans for business sellers. Prices are in kobo.
 * These are starting prices; change them here or from the admin later.
 */
class PlanSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [
            [
                'slug' => 'shop-basic-monthly',
                'name' => 'Shop Basic',
                'price' => 300_000,          // ₦3,000
                'interval' => 'monthly',
                'max_active_listings' => 50,
                'features' => ['Shop page with logo and banner', 'Up to 50 active listings', 'Shop badge on listings'],
            ],
            [
                'slug' => 'shop-basic-yearly',
                'name' => 'Shop Basic',
                'price' => 3_000_000,        // ₦30,000 (2 months free)
                'interval' => 'yearly',
                'max_active_listings' => 50,
                'features' => ['Shop page with logo and banner', 'Up to 50 active listings', 'Shop badge on listings'],
            ],
            [
                'slug' => 'shop-pro-monthly',
                'name' => 'Shop Pro',
                'price' => 800_000,          // ₦8,000
                'interval' => 'monthly',
                'max_active_listings' => 200,
                'features' => ['Everything in Basic', 'Up to 200 active listings', 'Shop analytics', '2 free boosts every month'],
            ],
            [
                'slug' => 'shop-pro-yearly',
                'name' => 'Shop Pro',
                'price' => 8_000_000,        // ₦80,000 (2 months free)
                'interval' => 'yearly',
                'max_active_listings' => 200,
                'features' => ['Everything in Basic', 'Up to 200 active listings', 'Shop analytics', '2 free boosts every month'],
            ],
        ];

        foreach ($plans as $plan) {
            Plan::updateOrCreate(['slug' => $plan['slug']], $plan + ['is_active' => true]);
        }
    }
}
