<?php

namespace App\Services;

use App\Models\SiteEnquiry;
use App\Support\AppSettings;
use App\Support\Emails;

/**
 * Emails a business once when an enquiry has sat unopened and still "new" for too long.
 * Replying (marking it contacted, won or lost) or opening it stops the reminder.
 */
class SiteEnquiryReminders
{
    /** Returns how many reminders went out. */
    public function sendDue(): int
    {
        $hours = (int) AppSettings::get('site_enquiry_reminder_hours');
        if ($hours <= 0) {
            return 0;
        }

        $due = SiteEnquiry::query()
            ->where('status', SiteEnquiry::NEW)
            ->whereNull('read_at')
            ->whereNull('reminded_at')
            ->where('created_at', '<=', now()->subHours($hours))
            // Not older than two days: a message that old is stale, and we won't nag about it.
            ->where('created_at', '>=', now()->subDays(2))
            ->with('site.shop.user')
            ->oldest()
            ->limit(200)
            ->get();

        $sent = 0;
        foreach ($due as $enquiry) {
            // Mark first, so a failed email never turns into a flood of repeats.
            $enquiry->forceFill(['reminded_at' => now()])->save();

            $waiting = SiteEnquiry::query()->where('site_id', $enquiry->site_id)->where('status', SiteEnquiry::NEW)->whereNull('read_at')->count();
            Emails::siteEnquiryReminder($enquiry, $waiting);
            $sent++;
        }

        return $sent;
    }
}
