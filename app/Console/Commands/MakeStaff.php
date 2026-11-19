<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\StaffRole;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Give someone a staff role (or take it away), e.g. the first Super admin on a new server.
 *   php artisan rezlify:staff you@example.com --role=admin         (Super admin)
 *   php artisan rezlify:staff them@example.com --role=finance      (any staff role, by its slug)
 *   php artisan rezlify:staff them@example.com --role=user         (no longer staff)
 */
class MakeStaff extends Command
{
    protected $signature = 'rezlify:staff {email} {--role=moderator : user, moderator, admin, or a staff role slug (e.g. finance)}';

    protected $description = 'Set a user\'s role (moderator or admin can use the moderation page)';

    public function handle(): int
    {
        $user = User::where('email', strtolower((string) $this->argument('email')))->first();
        if (! $user) {
            $this->error('No account with that email. They need to sign up first.');

            return self::FAILURE;
        }

        $option = (string) $this->option('role');
        $legacy = UserRole::tryFrom($option);
        $staffRole = $legacy ? null : StaffRole::where('slug', $option)->first();
        if (! $legacy && ! $staffRole) {
            $this->error('Role must be user, moderator, admin, or one of: '.StaffRole::pluck('slug')->implode(', ').'.');

            return self::FAILURE;
        }

        // Setting either one keeps the other in step (see User::booted).
        $legacy ? $user->forceFill(['role' => $legacy])->save() : $user->forceFill(['staff_role_id' => $staffRole->id])->save();
        $now = $user->fresh('staffRole');
        $this->info("{$now->name} is now: ".($now->staffRole?->name ?? 'a normal user').'.');

        return self::SUCCESS;
    }
}
