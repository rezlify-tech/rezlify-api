<?php

namespace App\Services\Moderation;

use App\Enums\ListingStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Listing;
use App\Models\ModerationLog;
use App\Models\StaffRole;
use App\Models\User;
use App\Services\Hosting\Hosting;
use App\Support\Emails;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Suspending and reinstating accounts. Used by the Reports queue and the Users page,
 * so both behave the same and everything lands in the moderation log.
 */
class UserModeration
{
    /** Signs them out everywhere, pauses their live ads (remembering which), and emails them. */
    public function suspend(User $user, User $by, string $note): void
    {
        $this->guard($user, $by);
        if ($user->status === UserStatus::Suspended) {
            throw new HttpException(422, 'This account is already suspended.');
        }

        DB::transaction(function () use ($user, $by, $note) {
            $user->forceFill(['status' => UserStatus::Suspended])->save();
            $user->tokens()->delete();

            $paused = Listing::where('user_id', $user->id)->where('status', ListingStatus::Active)->pluck('id');
            Listing::whereIn('id', $paused)->update(['status' => ListingStatus::Paused->value, 'updated_at' => now()]);

            ModerationLog::record($by, 'user', $user->id, 'suspended', $note, ['paused_listings' => $paused->all()]);
        });

        // Their own-code websites go offline with them.
        Hosting::syncFor($user);

        Emails::accountSuspended($user, $note);
    }

    /**
     * Lets them sign in again. With $restoreAds, the ads paused by the suspension go live again
     * (only those still paused; anything they or a moderator changed since is left alone).
     *
     * @return int how many ads went live again
     */
    public function reinstate(User $user, User $by, string $note, bool $restoreAds = true): int
    {
        if ($user->status === UserStatus::Active) {
            throw new HttpException(422, 'This account is already active.');
        }

        $restored = 0;
        DB::transaction(function () use ($user, $by, $note, $restoreAds, &$restored) {
            $user->forceFill(['status' => UserStatus::Active])->save();

            if ($restoreAds) {
                $log = ModerationLog::where('subject_type', 'user')->where('subject_id', $user->id)
                    ->where('action', 'suspended')->latest('id')->first();
                $ids = $log?->meta['paused_listings'] ?? [];
                if ($ids) {
                    $restored = Listing::whereIn('id', $ids)->where('user_id', $user->id)->where('status', ListingStatus::Paused)
                        ->update(['status' => ListingStatus::Active->value, 'updated_at' => now()]);
                }
            }

            ModerationLog::record($by, 'user', $user->id, 'reinstated', $note, ['restored_listings' => $restored]);
        });

        Hosting::syncFor($user);

        Emails::accountReinstated($user);

        return $restored;
    }

    /**
     * Give someone a staff role, or take it away (null). Needs staff.manage. Nobody changes their
     * own role; only a Super admin makes or unmakes Super admins; there's always one Super admin.
     */
    public function setStaffRole(User $user, User $by, ?StaffRole $role): void
    {
        if (! $by->hasPermission('staff.manage')) {
            throw new HttpException(403, 'Your role can\'t change staff.');
        }
        if ($user->id === $by->id) {
            throw new HttpException(422, "You can't change your own role.");
        }
        if (! $user->isActive()) {
            throw new HttpException(422, 'Reinstate this account before making them staff.');
        }
        $from = $user->staffRole;
        $touchesSuper = ($from?->isSuperAdmin() ?? false) || ($role?->isSuperAdmin() ?? false);
        if ($touchesSuper && ! $by->isSuperAdmin()) {
            throw new HttpException(403, 'Only a Super admin can make or change a Super admin.');
        }
        if ($from?->isSuperAdmin() && ! $role?->isSuperAdmin()
            && User::where('staff_role_id', $from->id)->where('status', 'active')->count() <= 1) {
            throw new HttpException(422, 'There must always be at least one Super admin.');
        }

        $user->forceFill(['staff_role_id' => $role?->id])->save();
        ModerationLog::record($by, 'user', $user->id, 'role_changed', ($from?->name ?? 'User').' → '.($role?->name ?? 'User'));
    }

    /** The old roles (user / moderator / admin), for older screens: same rules as above. */
    public function setRole(User $user, User $by, UserRole $role): void
    {
        $this->setStaffRole($user, $by, match ($role) {
            UserRole::Admin => StaffRole::where('slug', StaffRole::SUPER_ADMIN)->first(),
            UserRole::Moderator => $user->staffRole && ! $user->staffRole->isSuperAdmin()
                ? $user->staffRole
                : StaffRole::where('slug', StaffRole::MODERATOR)->first(),
            UserRole::User => null,
        });
    }

    /** Moderators can't act on staff; admins can act on moderators but not other admins. */
    private function guard(User $user, User $by): void
    {
        if ($user->id === $by->id) {
            throw new HttpException(422, "You can't suspend yourself.");
        }
        // Staff: only those who manage staff can suspend them, and a Super admin can't be suspended here.
        if ($user->isSuperAdmin() || ($user->isStaff() && ! $by->hasPermission('staff.manage'))) {
            throw new HttpException(422, "Staff accounts can't be suspended here.");
        }
    }
}
