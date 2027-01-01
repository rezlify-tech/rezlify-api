<?php

namespace App\Services\Rezai;

use App\Models\AiTopUp;
use App\Models\RezaiProject;
use App\Models\User;
use App\Services\Payments\Paystack;
use App\Support\AiAllowance;
use App\Support\AppSettings;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What building costs and what a person has. Free credits are used first, then the monthly plan's, then bought ones.
 */
class Credits
{
    public static function costNew(): int
    {
        return (int) AppSettings::get('rezai_cost_new');
    }

    public static function costChange(): int
    {
        return (int) AppSettings::get('rezai_cost_change');
    }

    public static function cost(RezaiProject $project): int
    {
        return $project->version > 0 ? self::costChange() : self::costNew();
    }

    public static function freeLeft(string $userId): int
    {
        $today = self::today();
        $used = DB::table('rezai_free_uses')->where('user_id', $userId)->where('day', $today)->sum('used');
        $month = DB::table('rezai_free_uses')->where('user_id', $userId)->whereBetween('day', [substr($today, 0, 8).'01', $today])->sum('used');

        return max(0, (int) min((int) AppSettings::get('rezai_free_daily') - $used, (int) AppSettings::get('rezai_free_monthly') - $month));
    }

    /** When free credits are next given, for the words on screen. Null when none are given at all. */
    public static function freeReturns(string $userId): ?string
    {
        $monthly = (int) AppSettings::get('rezai_free_monthly');
        if ((int) AppSettings::get('rezai_free_daily') < 1 || $monthly < 1) {
            return null;
        }
        $today = self::today();
        $month = DB::table('rezai_free_uses')->where('user_id', $userId)->whereBetween('day', [substr($today, 0, 8).'01', $today])->sum('used');

        return $month >= $monthly ? 'next month' : 'tomorrow';
    }

    public static function paidLeft(string $userId): int
    {
        return AiAllowance::left($userId, 'rezai');
    }

    /** Refuses before anything is written, saying what more would cost. */
    public static function mustHave(string $userId, int $cost, bool $change): void
    {
        $have = self::freeLeft($userId) + self::paidLeft($userId);
        if ($have >= $cost) {
            return;
        }
        $what = $change ? 'A change' : 'A new website';
        $message = "{$what} uses {$cost} ".($cost === 1 ? 'credit' : 'credits')." and you have {$have}. Free credits come back later, or add more now.";
        $offer = self::offer();
        if ($offer) {
            throw new HttpResponseException(response()->json(['message' => $message, 'errors' => ['request' => [$message]], 'top_up' => $offer], 422));
        }
        throw ValidationException::withMessages(['request' => "{$what} uses {$cost} ".($cost === 1 ? 'credit' : 'credits')." and you have {$have}. Please come back later."]);
    }

    /** @return array{day: string, free: int, lots: array<int, int>} where they came from, for giving back */
    public static function spend(string $userId, int $cost): array
    {
        return DB::transaction(function () use ($userId, $cost) {
            // One spend at a time for each person.
            User::query()->whereKey($userId)->lockForUpdate()->first();
            $today = self::today();
            $free = min($cost, self::freeLeft($userId));
            if ($free > 0) {
                DB::table('rezai_free_uses')->insertOrIgnore(['user_id' => $userId, 'day' => $today, 'used' => 0]);
                DB::table('rezai_free_uses')->where('user_id', $userId)->where('day', $today)->increment('used', $free);
            }

            $owed = $cost - $free;
            $lots = [];
            $live = $owed === 0 ? [] : AiTopUp::query()->where('user_id', $userId)->where('feature', 'rezai')->where('status', AiTopUp::PAID)
                ->where('expires_at', '>', now())->whereColumn('used', '<', 'uses')
                ->orderByRaw("case when kind in ('plan', 'renewal') then 0 else 1 end")->orderBy('expires_at')->lockForUpdate()->get();
            foreach ($live as $lot) {
                $take = min($owed, $lot->uses - $lot->used);
                if ($take > 0) {
                    $lot->increment('used', $take);
                    $lots[$lot->id] = $take;
                    $owed -= $take;
                }
            }
            abort_if($owed > 0, 422, 'You do not have enough credits for that.');

            return ['day' => $today, 'free' => $free, 'lots' => $lots];
        });
    }

    /** @param  array{day: string, free: int, lots: array<int, int>}  $taken */
    public static function refund(string $userId, array $taken): void
    {
        DB::transaction(function () use ($userId, $taken) {
            if ($taken['free'] > 0) {
                $row = DB::table('rezai_free_uses')->where('user_id', $userId)->where('day', $taken['day'])->lockForUpdate()->first();
                if ($row) {
                    DB::table('rezai_free_uses')->where('id', $row->id)->update(['used' => max(0, $row->used - $taken['free'])]);
                }
            }
            foreach ($taken['lots'] as $id => $count) {
                $lot = AiTopUp::query()->where('user_id', $userId)->whereKey($id)->lockForUpdate()->first();
                $lot?->forceFill(['used' => max(0, $lot->used - $count)])->save();
            }
        });
    }

    /** @return array{packs: list<array{id: string, price: int, credits: int}>, plan: array{price: int, credits: int}|null}|null */
    public static function offer(): ?array
    {
        if (! Paystack::enabled()) {
            return null;
        }
        // Paystack takes nothing under ₦50.
        $packs = [];
        foreach (['small', 'medium', 'large'] as $id) {
            $price = (int) AppSettings::get("rezai_pack_{$id}_price");
            if ($price >= 50) {
                $packs[] = ['id' => $id, 'price' => $price, 'credits' => (int) AppSettings::get("rezai_pack_{$id}_credits")];
            }
        }
        $price = (int) AppSettings::get('rezai_plan_price');
        $plan = $price >= 50 ? ['price' => $price, 'credits' => (int) AppSettings::get('rezai_plan_credits')] : null;

        return $packs || $plan ? ['packs' => $packs, 'plan' => $plan] : null;
    }

    private static function today(): string
    {
        return now('Africa/Lagos')->toDateString();
    }
}
