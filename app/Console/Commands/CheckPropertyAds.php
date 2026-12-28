<?php

namespace App\Console\Commands;

use App\Enums\ListingStatus;
use App\Models\Listing;
use App\Support\AppSettings;
use App\Support\Emails;
use App\Support\Property;
use Illuminate\Console\Command;

/** Asks posters of older property ads whether they are still available, and hides the ones nobody answers for. */
class CheckPropertyAds extends Command
{
    protected $signature = 'property:check';

    protected $description = 'Ask "still available?" on older property ads and hide unanswered ones';

    public function handle(): int
    {
        $days = max(7, (int) AppSettings::get('property_confirm_days'));
        // Only property ads have confirmed_at.
        $live = fn () => Listing::query()->where('status', ListingStatus::Active)->whereNotNull('confirmed_at')->with('user');

        $live()->whereNull('asked_at')->where('confirmed_at', '<', now()->subDays($days))->limit(500)->get()
            ->each(function (Listing $listing) {
                $listing->forceFill(['asked_at' => now()])->save();
                Emails::propertyStillAvailable($listing);
            });

        $live()->where('asked_at', '<=', now()->subDays(Property::GRACE_DAYS))->limit(500)->get()
            ->each(function (Listing $listing) {
                $listing->forceFill(['status' => ListingStatus::Paused])->save();
                Emails::propertyHidden($listing);
            });

        return self::SUCCESS;
    }
}
