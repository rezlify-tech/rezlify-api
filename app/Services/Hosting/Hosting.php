<?php

namespace App\Services\Hosting;

use App\Enums\UserStatus;
use App\Models\HostedSite;
use App\Models\User;
use App\Support\SiteSectionTypes;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Hosted websites on disk: {path}/{name}/v1, v2… and a "live" link to the one visitors see.
 * No link means the site is offline.
 */
class Hosting
{
    /** Words an address may not contain, so nobody poses as us or as a place that holds money. */
    private const NOT_INSIDE = ['rezlify', 'paystack', 'flutterwave', 'moniepoint', 'palmpay', 'opaypay', 'gtbank', 'accessbank', 'zenithbank', 'firstbank', 'ubabank'];

    /** Why this address cannot be used, or null if it is free. */
    public static function nameProblem(string $name): ?string
    {
        if (! preg_match('/^[a-z0-9](?:[a-z0-9-]{1,28}[a-z0-9])$/', $name)) {
            return 'Use 3 to 30 letters, numbers or hyphens, not starting or ending with a hyphen.';
        }
        if (in_array($name, SiteSectionTypes::RESERVED_NAMES, true)
            || array_filter(self::NOT_INSIDE, fn ($word) => str_contains(str_replace('-', '', $name), $word))) {
            return 'That address is not available.';
        }

        return HostedSite::query()->where('name', $name)->exists() ? 'That address is taken.' : null;
    }

    public static function folder(HostedSite $site): string
    {
        return rtrim(config('hosting.path'), '/').'/'.$site->name;
    }

    /**
     * Puts a new version live. The writer fills the folder it is given and says what it wrote.
     *
     * @param  Closure(string): array{files: int, bytes: int}  $write
     */
    public static function publish(HostedSite $site, string $source, Closure $write): void
    {
        if ((float) @disk_free_space(storage_path()) < config('hosting.min_free_bytes')) {
            throw ValidationException::withMessages(['file' => 'Publishing is paused for a short while. Please try again later.']);
        }

        Cache::lock('hosting:'.$site->id, 120)->block(10, function () use ($site, $source, $write) {
            $number = (int) $site->versions()->max('number') + 1;
            $folder = self::folder($site).'/v'.$number;
            File::deleteDirectory($folder);
            File::ensureDirectoryExists(self::folder($site), 0755);

            try {
                $written = $write($folder);
                $doubts = Safety::guard($site, $folder);
            } catch (Throwable $e) {
                File::deleteDirectory($folder);
                throw $e;
            }

            $site->versions()->create(['number' => $number, 'source' => $source] + $written);
            // Publishing again brings back a site its owner had taken down.
            $site->forceFill(['live_version' => $number, 'taken_down_at' => null])->save();
            $site->touch();
            self::sync($site);
            self::prune($site);
            foreach ($doubts as $doubt) {
                Safety::flag($site, $doubt);
            }
        });
    }

    /** Points "live" at the right version, or removes it when the site should be offline. */
    public static function sync(HostedSite $site): void
    {
        $link = self::folder($site).'/live';
        $owner = $site->user()->first();
        $online = $site->live_version && ! $site->taken_down_at && ! $site->removed_at
            && $owner && ! $owner->trashed() && $owner->status !== UserStatus::Suspended;

        if (! $online) {
            if (is_link($link)) {
                unlink($link);
            }

            return;
        }

        File::ensureDirectoryExists(self::folder($site), 0755);
        // Make the new link beside the old one, then swap them in one step.
        $next = $link.'.next';
        if (is_link($next)) {
            unlink($next);
        }
        symlink('v'.$site->live_version, $next);
        rename($next, $link);
    }

    /** The owner deletes a website for good: files, versions and reports go, and the address is free again. */
    public static function delete(HostedSite $site): void
    {
        Cache::lock('hosting:'.$site->id, 120)->block(10, function () use ($site) {
            $link = self::folder($site).'/live';
            if (is_link($link)) {
                unlink($link);
            }
            File::deleteDirectory(self::folder($site));
            $site->delete();
        });
    }

    public static function syncFor(User $user): void
    {
        HostedSite::query()->where('user_id', $user->id)->get()->each(fn (HostedSite $site) => self::sync($site));
    }

    /** A closed account: the files go and the address is free again. */
    public static function forget(User $user): void
    {
        HostedSite::query()->where('user_id', $user->id)->get()->each(function (HostedSite $site) {
            File::deleteDirectory(self::folder($site));
            $site->delete();
        });
    }

    /** Keeps the latest few versions, and always the live one. */
    private static function prune(HostedSite $site): void
    {
        $site->versions()->get()->slice(config('hosting.versions_kept'))
            ->reject(fn ($version) => $version->number === $site->live_version)
            ->each(function ($version) use ($site) {
                File::deleteDirectory(self::folder($site).'/v'.$version->number);
                $version->delete();
            });
    }
}
