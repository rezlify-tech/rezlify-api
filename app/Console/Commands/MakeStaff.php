<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Give someone moderator or admin access (or take it away).
 *   php artisan rezlify:staff you@example.com --role=admin
 *   php artisan rezlify:staff them@example.com --role=user
 */
class MakeStaff extends Command
{
    protected $signature = 'rezlify:staff {email} {--role=moderator : user, moderator or admin}';

    protected $description = 'Set a user\'s role (moderator or admin can use the moderation page)';

    public function handle(): int
    {
        $role = UserRole::tryFrom((string) $this->option('role'));
        if (! $role) {
            $this->error('Role must be user, moderator or admin.');

            return self::FAILURE;
        }

        $user = User::where('email', strtolower((string) $this->argument('email')))->first();
        if (! $user) {
            $this->error('No account with that email. They need to sign up first.');

            return self::FAILURE;
        }

        $user->forceFill(['role' => $role])->save();
        $this->info("{$user->name} is now: {$role->value}.");

        return self::SUCCESS;
    }
}
