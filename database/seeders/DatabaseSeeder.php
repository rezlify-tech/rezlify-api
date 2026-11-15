<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            StateCitySeeder::class,
            CategorySeeder::class,
            PlanSeeder::class,
        ]);

        // A login for local testing only. Never created in production.
        if (app()->isLocal()) {
            User::firstOrCreate(
                ['email' => 'test@rezlify.com'],
                ['name' => 'Test User', 'password' => Hash::make('password')],
            );

            $this->call(DemoListingSeeder::class);
        }
    }
}
