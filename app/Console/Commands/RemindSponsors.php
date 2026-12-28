<?php

namespace App\Console\Commands;

use App\Enums\ListingStatus;
use App\Models\Listing;
use App\Services\Payments\SponsorPayments;
use App\Support\AppSettings;
use App\Support\Emails;
use Illuminate\Console\Command;

/** Tells sellers about sponsoring: quiet ads once, and sponsored days a day before they end. */
class RemindSponsors extends Command
{
    protected $signature = 'sponsor:remind';

    protected $description = 'Email sellers about quiet ads and sponsored days that are ending';

    public function handle(): int
    {
        if (! SponsorPayments::open()) {
            return self::SUCCESS;
        }

        Listing::query()->where('status', ListingStatus::Active)->whereBetween('boosted_until', [now(), now()->addDay()])
            ->whereNull('sponsor_end_mailed_at')->with('user')->limit(500)->get()
            ->each(function (Listing $listing) {
                $this->mark($listing, 'sponsor_end_mailed_at');
                Emails::sponsorEnding($listing);
            });

        $few = (int) AppSettings::get('sponsor_remind_views');
        if ($few === 0) {
            return self::SUCCESS;
        }
        $done = [];
        Listing::query()->where('status', ListingStatus::Active)
            ->whereBetween('published_at', [now()->subDays(30), now()->subDays(3)])
            ->where('views_count', '<', $few)->whereNull('sponsor_nudged_at')->whereNull('boosted_until')
            ->whereHas('user', fn ($q) => $q->whereNull('marketing_unsubscribed_at')->whereNotNull('email'))
            // One a month for each seller.
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('listings as other')->whereColumn('other.user_id', 'listings.user_id')->where('other.sponsor_nudged_at', '>', now()->subDays(30)))
            ->with('user')->orderByDesc('published_at')->limit(500)->get()
            ->each(function (Listing $listing) use (&$done) {
                if (isset($done[$listing->user_id])) {
                    return;
                }
                $done[$listing->user_id] = true;
                $this->mark($listing, 'sponsor_nudged_at');
                Emails::sponsorSuggest($listing);
            });

        return self::SUCCESS;
    }

    private function mark(Listing $listing, string $column): void
    {
        $listing->timestamps = false;
        $listing->forceFill([$column => now()])->save();
    }
}
