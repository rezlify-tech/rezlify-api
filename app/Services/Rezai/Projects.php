<?php

namespace App\Services\Rezai;

use App\Models\RezaiProject;
use App\Models\User;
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

    /** A build that failed does not count. */
    public static function refund(string $userId): void
    {
        if ((int) Cache::get(self::key($userId), 0) > 0) {
            Cache::decrement(self::key($userId));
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
    }

    private static function key(string $userId): string
    {
        return 'rezai:used:'.$userId.':'.now('Africa/Lagos')->toDateString();
    }
}
