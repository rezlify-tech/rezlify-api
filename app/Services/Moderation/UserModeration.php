<?php

namespace App\Services\Moderation;

use App\Enums\ListingStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Listing;
use App\Models\ModerationLog;
use App\Models\User;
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

        Emails::accountReinstated($user);

        return $restored;
    }

    /** Admins only. Nobody changes their own role, and there's always at least one admin. */
    public function setRole(User $user, User $by, UserRole $role): void
    {
        if ($by->role !== UserRole::Admin) {
            throw new HttpException(403, 'Only admins can change roles.');
        }
        if ($user->id === $by->id) {
            throw new HttpException(422, "You can't change your own role.");
        }
        if ($user->role === UserRole::Admin && $role !== UserRole::Admin && User::where('role', UserRole::Admin)->count() <= 1) {
            throw new HttpException(422, 'There must always be at least one admin.');
        }

        $from = $user->role->value;
        $user->forceFill(['role' => $role])->save();
        ModerationLog::record($by, 'user', $user->id, 'role_changed', "{$from} → {$role->value}");
    }

    /** Moderators can't act on staff; admins can act on moderators but not other admins. */
    private function guard(User $user, User $by): void
    {
        if ($user->id === $by->id) {
            throw new HttpException(422, "You can't suspend yourself.");
        }
        if ($user->role === UserRole::Admin || ($user->isStaff() && $by->role !== UserRole::Admin)) {
            throw new HttpException(422, "Staff accounts can't be suspended here.");
        }
    }
}
