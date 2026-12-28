<?php

namespace App\Console\Commands;

use App\Models\BookingPayout;
use App\Models\BookSalePayout;
use App\Models\EventPayout;
use App\Models\Payout;
use App\Models\SiteOrderPayout;
use App\Models\User;
use App\Support\Emails;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Emails staff about payouts that haven't reached the person they're for: failed (after giving the
 * retries half an hour), or still "processing" after a day. Each problem is emailed once.
 */
class AlertStuckMoney extends Command
{
    protected $signature = 'money:alert';

    protected $description = 'Email staff about payouts that have failed or are stuck';

    private const KINDS = [
        Payout::class => 'Buy now order',
        BookingPayout::class => 'Booking',
        EventPayout::class => 'Event tickets',
        BookSalePayout::class => 'Book sale',
        SiteOrderPayout::class => 'Website order',
    ];

    public function handle(): int
    {
        $found = [];

        foreach (self::KINDS as $model => $kind) {
            $model::query()
                ->where(fn ($q) => $q
                    ->where(fn ($f) => $f->where('status', 'failed')->where('created_at', '<=', now()->subMinutes(30)))
                    ->orWhere(fn ($p) => $p->where('status', 'processing')->where('updated_at', '<=', now()->subDay())))
                ->orderBy('id')
                ->each(function ($payout) use ($kind, &$found) {
                    $status = $payout->status instanceof \BackedEnum ? $payout->status->value : $payout->status;
                    // Not a problem: ticket money on its way to being sent (or held because staff stopped the event).
                    if ($payout->failure_reason === 'Waiting to be sent') {
                        return;
                    }
                    $reason = $status === 'processing' ? 'Still processing after a day' : ($payout->failure_reason ?: 'The transfer failed');
                    $key = class_basename($payout).':'.$payout->getKey().':'.md5($reason);
                    if (DB::table('money_alerts')->where('key', $key)->exists()) {
                        return;
                    }
                    $found[$key] = $kind.' '.$this->name($payout).': ₦'.number_format($payout->amount / 100, $payout->amount % 100 ? 2 : 0)
                        .' to '.(User::query()->whereKey($payout->user_id)->value('name') ?? 'a user').'. '.$reason.'.';
                });
        }

        if ($found === []) {
            return self::SUCCESS;
        }

        Emails::moneyStuck(array_values($found));
        DB::table('money_alerts')->insertOrIgnore(array_map(fn (string $key) => ['key' => $key, 'created_at' => now()], array_keys($found)));
        $this->info('Emailed staff about '.count($found).' payout(s).');

        return self::SUCCESS;
    }

    private function name(Model $payout): string
    {
        $payout->loadMissing($payout instanceof EventPayout ? 'event' : ($payout instanceof BookingPayout ? 'booking' : ($payout instanceof BookSalePayout ? [] : 'order')));

        return (string) match (true) {
            $payout instanceof Payout, $payout instanceof SiteOrderPayout => $payout->order?->reference ?? '#'.$payout->getKey(),
            $payout instanceof BookingPayout => $payout->booking?->reference ?? '#'.$payout->getKey(),
            $payout instanceof EventPayout => '"'.($payout->event?->title ?? '#'.$payout->getKey()).'"',
            default => '#'.$payout->getKey(),
        };
    }
}
