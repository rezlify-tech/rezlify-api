<?php

namespace App\Services\Rezai;

use App\Models\RezaiProject;
use App\Models\User;
use App\Support\AiAllowance;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

/** The daily free allowance, and clearing up a project's files. */
class Projects
{
    public static function left(string $userId): int
    {
        return max(0, (int) config('rezai.daily_limit') - (int) Cache::get(self::key($userId), 0));
    }

    public static function spend(string $userId): void
    {
        Cache::add(self::key($userId), 0, now()->addDays(2));
        Cache::increment(self::key($userId));
    }

    /** Takes a free build while today has one, otherwise a paid one. */
    public static function charge(RezaiProject $project): void
    {
        if (self::left($project->user_id) > 0) {
            Cache::forget(self::paidKey($project->id));
            self::spend($project->user_id);

            return;
        }
        AiAllowance::spend($project->user_id, 'rezai');
        Cache::put(self::paidKey($project->id), true, now()->addDays(2));
    }

    /** The build failed: whatever it took goes back. */
    public static function giveBack(RezaiProject $project): void
    {
        if (Cache::pull(self::paidKey($project->id))) {
            AiAllowance::giveBack($project->user_id, 'rezai');
        } else {
            self::refund($project->user_id);
        }
    }

    private static function paidKey(string $projectId): string
    {
        return 'rezai:paid:'.$projectId;
    }

    /** A build that failed does not count. */
    public static function refund(string $userId): void
    {
        if ((int) Cache::get(self::key($userId), 0) > 0) {
            Cache::decrement(self::key($userId));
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
    }

    private static function key(string $userId): string
    {
        return 'rezai:used:'.$userId.':'.now('Africa/Lagos')->toDateString();
    }
}
