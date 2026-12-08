<?php

namespace App\Console\Commands;

use App\Services\SiteEnquiryReminders;
use Illuminate\Console\Command;

/** Emails businesses about enquiries nobody has opened yet. Runs every 15 minutes (routes/console.php). */
class RemindSiteEnquiries extends Command
{
    protected $signature = 'siteenquiries:remind';

    protected $description = 'Remind businesses about website enquiries they have not opened';

    public function handle(SiteEnquiryReminders $reminders): int
    {
        $count = $reminders->sendDue();
        if ($count) {
            $this->info("Sent {$count} enquiry reminder(s).");
        }

        return self::SUCCESS;
    }
}
