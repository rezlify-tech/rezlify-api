<?php

namespace App\Console\Commands;

use App\Models\SiteGallery;
use App\Support\Emails;
use App\Support\GalleryPacks;
use Illuminate\Console\Command;

/**
 * Emails the owner of a client project 7 days before its extra room ends, and again when it has ended.
 * Each email is sent once per pack: buying more room moves the end date and so starts fresh. Runs daily.
 */
class RemindGalleryPacks extends Command
{
    protected $signature = 'gallerypacks:remind';

    protected $description = 'Email owners whose extra gallery room is about to end, or has ended';

    public function handle(): int
    {
        $sent = 0;

        SiteGallery::query()
            ->with('user')
            ->whereNotNull('limit_expires_at')
            ->where('photo_limit', '>', GalleryPacks::freePhotos())
            ->where('limit_expires_at', '<=', now()->addDays(7)->endOfDay())
            // Stop once the "ended" email has had a week to land.
            ->where('limit_expires_at', '>=', now()->subDays(7))
            ->chunkById(200, function ($galleries) use (&$sent) {
                foreach ($galleries as $gallery) {
                    $stage = $gallery->limit_expires_at->isPast() ? 'ended' : '7';
                    $key = $stage.'@'.$gallery->limit_expires_at->toDateString();
                    if ($gallery->pack_reminder === $key) {
                        continue;
                    }

                    Emails::galleryPackReminder($gallery, $stage);
                    $gallery->forceFill(['pack_reminder' => $key])->save();
                    $sent++;
                }
            });

        if ($sent) {
            $this->info("Sent {$sent} reminder(s).");
        }

        return self::SUCCESS;
    }
}
