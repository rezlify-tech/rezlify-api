<?php

namespace App\Support;

use App\Models\Site;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who a promotional email can go to. Everyone here has a confirmed email address, an active
 * account, and has not unsubscribed. "Just me" is for a full dress rehearsal.
 */
class MailAudience
{
    /** Tables that might hold books, in the order to try. Needs a user_id column. */
    private const BOOK_TABLES = ['sermon_books', 'books'];

    /** @return array<string, array{label: string, hint: string}> */
    public static function segments(): array
    {
        return [
            'me' => ['label' => 'Just me', 'hint' => 'Only your own account. A safe way to see the real thing.'],
            'everyone' => ['label' => 'Everyone', 'hint' => 'All active users with a confirmed email.'],
            'authors' => ['label' => 'Book authors', 'hint' => 'People who have started a book.'],
            'sites' => ['label' => 'Website owners', 'hint' => 'People who have a Rezlify website.'],
            'sellers' => ['label' => 'Sellers', 'hint' => 'People with a verified bank account for payouts.'],
            'verified' => ['label' => 'ID verified', 'hint' => 'People whose identity has been approved.'],
            'quiet' => ['label' => 'Not seen in 30 days', 'hint' => 'People who have not visited lately.'],
        ];
    }

    public static function query(string $segment, ?User $me = null): Builder
    {
        if ($segment === 'me') {
            return User::query()->whereKey($me?->getKey() ?? '0');
        }

        $q = User::query()
            ->where('status', 'active')
            ->whereNotNull('email')
            ->whereNotNull('email_verified_at')
            ->whereNull('marketing_unsubscribed_at');

        return match ($segment) {
            'authors' => self::authors($q),
            'sites' => $q->whereIn('id', Site::query()->whereNotNull('user_id')->select('user_id')),
            'sellers' => $q->whereHas('payoutAccounts', fn ($a) => $a->whereNotNull('verified_at')),
            'verified' => $q->whereNotNull('verified_at'),
            'quiet' => $q->where(fn ($w) => $w->whereNull('last_seen_at')->orWhere('last_seen_at', '<', now()->subDays(30))),
            default => $q,
        };
    }

    private static function authors(Builder $q): Builder
    {
        $table = self::bookTable();

        return $table
            ? $q->whereIn('id', DB::table($table)->whereNotNull('user_id')->select('user_id'))
            : $q->whereRaw('1 = 0');
    }

    public static function bookTable(): ?string
    {
        foreach (self::BOOK_TABLES as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'user_id')) {
                return $table;
            }
        }

        return null;
    }

    /** @return list<array{key: string, label: string, hint: string, count: int, available: bool}> */
    public static function overview(?User $me): array
    {
        $out = [];
        foreach (self::segments() as $key => $info) {
            $out[] = $info + [
                'key' => $key,
                'count' => self::query($key, $me)->count(),
                'available' => $key !== 'authors' || self::bookTable() !== null,
            ];
        }

        return $out;
    }
}
