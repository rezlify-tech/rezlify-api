<?php

namespace Database\Seeders;

use App\Enums\ListingStatus;
use App\Models\Category;
use App\Models\City;
use App\Models\Listing;
use App\Models\PayoutAccount;
use App\Models\State;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Sample sellers and ads for local development only, so the website has something to show.
 * Run: php artisan db:seed --class=DemoListingSeeder
 * Safe to run again: it updates the same ads instead of duplicating them.
 */
class DemoListingSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->warn('Skipped: demo listings are never added in production.');

            return;
        }

        // A verified seller with a verified bank account: their ads get "Buy now".
        $tunde = $this->seller('tunde@rezlify.test', 'Tunde Gadgets', 'Ondo', 'Akure', verified: true, rating: [4.8, 23]);
        $amaka = $this->seller('amaka@rezlify.test', 'Amaka Laptops', 'Lagos', 'Yaba', verified: true, rating: [4.6, 11]);
        // An unverified seller: buyers can only chat.
        $femi = $this->seller('femi@rezlify.test', 'Femi O.', 'Rivers', 'Port Harcourt', verified: false, rating: [4.2, 3]);

        $ads = [
            [$tunde, 'mobile-phones', 'iPhone 13 Pro 256GB, Sierra Blue, Face ID working', 685000, true, 'foreign_used', 'Ondo', 'Akure', 2,
                ['brand' => 'Apple', 'model' => 'iPhone 13 Pro', 'storage' => '256GB', 'ram' => '6GB', 'battery_health' => '88', 'colour' => 'Sierra Blue', 'dual_sim' => 'no'],
                'Clean UK-used iPhone 13 Pro. Face ID and True Tone work perfectly, no repairs, battery health 88%. Comes with a case and a charging cable.'],
            [$amaka, 'laptops', 'HP EliteBook 840 G5, Core i5, 16GB RAM, 512GB SSD', 320000, true, 'foreign_used', 'Lagos', 'Yaba', 5,
                ['brand' => 'HP', 'model' => 'EliteBook 840 G5', 'processor' => 'Intel Core i5', 'ram' => '16GB', 'storage' => '512GB', 'storage_type' => 'SSD', 'screen_size' => '14', 'touchscreen' => 'no'],
                'Very neat EliteBook with a backlit keyboard and fingerprint reader. Battery lasts about 4 hours. Ideal for students and office work.'],
            [$tunde, 'laptops', 'MacBook Air M2 13", 8GB RAM, 256GB SSD, Midnight', 980000, false, 'foreign_used', 'Ondo', 'Akure', 9,
                ['brand' => 'Apple', 'model' => 'MacBook Air M2', 'processor' => 'Apple M2', 'ram' => '8GB', 'storage' => '256GB', 'storage_type' => 'SSD', 'screen_size' => '13.6', 'touchscreen' => 'no'],
                'US-used MacBook Air M2 in Midnight. 41 battery cycles, no scratches on the screen. Original charger included.'],
            [$amaka, 'mobile-phones', 'Samsung Galaxy A55 5G 128GB, sealed in box', 470000, false, 'brand_new', 'Lagos', 'Ikeja', 20,
                ['brand' => 'Samsung', 'model' => 'Galaxy A55 5G', 'storage' => '128GB', 'ram' => '8GB', 'colour' => 'Awesome Navy', 'dual_sim' => 'yes'],
                'Brand new and sealed Galaxy A55 5G with one year warranty. Dual SIM. Delivery within Lagos available.'],
            [$femi, 'video-games-consoles', 'PS5 Slim Disc Edition + 2 controllers + FC 25', 720000, true, 'foreign_used', 'Rivers', 'Port Harcourt', 30,
                [],
                'PS5 Slim disc edition, barely used. Comes with two DualSense controllers and EA FC 25. Can test before you pay.'],
            [$femi, 'textbooks', 'CSC 201 Textbook + Past Questions (2019–2025)', 6500, false, 'nigerian_used', 'Ondo', 'Akure', 48,
                [],
                'Computer science textbook for CSC 201 with past questions from 2019 to 2025. Some highlights inside, all pages intact.'],
        ];

        foreach ($ads as [$seller, $categorySlug, $title, $naira, $negotiable, $condition, $stateName, $cityName, $hoursAgo, $specs, $description]) {
            $category = Category::with('fields')->where('slug', $categorySlug)->first();
            $state = State::where('name', $stateName)->first();
            $city = $state ? City::where('state_id', $state->id)->where('name', $cityName)->first() : null;

            if (! $category || ! $city) {
                $this->command?->warn("Skipped \"{$title}\": category or city not found.");

                continue;
            }

            // Fill any required fields the sample didn't set, so the ad is valid for its category.
            foreach ($category->fields as $field) {
                if ($field->is_required && empty($specs[$field->key])) {
                    $specs[$field->key] = $field->type === 'select' ? ($field->options[0] ?? 'Other') : 'Other';
                }
            }

            $listing = Listing::withTrashed()->firstOrNew(['user_id' => $seller->id, 'title' => $title]);
            $listing->fill([
                'category_id' => $category->id,
                'description' => $description,
                'price' => $naira * 100,
                'is_negotiable' => $negotiable,
                'condition' => $condition,
                'quantity' => 1,
                'delivery_options' => ['meetup', 'seller_delivery'],
                'specs' => $specs,
                'state_id' => $state->id,
                'city_id' => $city->id,
            ]);
            $listing->forceFill([
                'user_id' => $seller->id,
                'status' => ListingStatus::Active,
                'published_at' => now()->subHours($hoursAgo),
                'deleted_at' => null,
            ])->save();
        }

        $this->command?->info('Demo listings ready. Sellers sign in with password: password');
    }

    private function seller(string $email, string $name, string $stateName, string $cityName, bool $verified, array $rating): User
    {
        $state = State::where('name', $stateName)->first();
        $city = $state ? City::where('state_id', $state->id)->where('name', $cityName)->first() : null;

        $user = User::firstOrNew(['email' => $email]);
        $user->fill(['name' => $name, 'password' => Hash::make('password')]);
        $user->forceFill([
            'state_id' => $state?->id,
            'city_id' => $city?->id,
            'email_verified_at' => now(),
            'verified_at' => $verified ? now() : null,
            'rating_avg' => $rating[0],
            'rating_count' => $rating[1],
            'created_at' => $user->created_at ?? now()->subMonths(8),
        ])->save();

        if ($verified && ! $user->payoutAccounts()->exists()) {
            $account = new PayoutAccount([
                'bank_code' => '090110',
                'bank_name' => 'VFD Microfinance Bank',
                'account_number' => '10'.random_int(10000000, 99999999),
                'account_name' => strtoupper($name),
                'is_default' => true,
            ]);
            $account->user_id = $user->id;
            $account->forceFill(['verified_at' => now()])->save();
        }

        return $user;
    }
}
