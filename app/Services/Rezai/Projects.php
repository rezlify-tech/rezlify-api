<?php

namespace App\Services\Rezai;

use App\Models\RezaiPlan;
use App\Models\RezaiProject;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

/** The daily free allowance, and clearing up a project's files. */
class Projects
{
    /** Free credits that can still be used today. */
    public static function left(string $userId): int
    {
        return Credits::freeLeft($userId);
    }

    /** Takes the credits for this build, and remembers where they came from. */
    public static function charge(RezaiProject $project): void
    {
        $project->forceFill(['charge' => Credits::spend($project->user_id, Credits::cost($project))])->save();
    }

    /** The build failed: whatever it took goes back, once. */
    public static function giveBack(RezaiProject $project): void
    {
        $taken = $project->charge;
        if ($taken) {
            Credits::refund($project->user_id, $taken);
            $project->forceFill(['charge' => null])->save();
        }
    }

    public static function plansLeft(string $userId): int
    {
        return max(0, (int) config('rezai.daily_plans') - (int) Cache::get(self::key($userId).':plans', 0));
    }

    public static function planSpend(string $userId): void
    {
        Cache::add(self::key($userId).':plans', 0, now()->addDays(2));
        Cache::increment(self::key($userId).':plans');
    }

    /** A plan that failed does not count. */
    public static function planRefund(string $userId): void
    {
        if ((int) Cache::get(self::key($userId).':plans', 0) > 0) {
            Cache::decrement(self::key($userId).':plans');
        }
    }

    public static function delete(RezaiProject $project): void
    {
        File::deleteDirectory($project->folder());
        $project->delete();
    }

    /** A closed account. */
    public static function forget(User $user): void
    {
        RezaiProject::query()->where('user_id', $user->id)->get()->each(fn (RezaiProject $p) => self::delete($p));
        Pictures::forget($user->id);
        // Saved business details go with the account.
        \App\Models\RezaiProfile::query()->where('user_id', $user->id)->update(['business' => null]);
        // No more charges for a closed account.
        RezaiPlan::query()->where('user_id', $user->id)->delete();
    }

    private static function key(string $userId): string
    {
        return 'rezai:used:'.$userId.':'.now('Africa/Lagos')->toDateString();
    }
}
