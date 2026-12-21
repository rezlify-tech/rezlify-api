<?php

namespace App\Console\Commands;

use App\Support\MailSender;
use Illuminate\Console\Command;

class MailingRun extends Command
{
    protected $signature = 'mailing:run';

    protected $description = 'Start scheduled promotional emails and send the next small batch';

    public function handle(): int
    {
        $sent = (new MailSender)->run();
        if ($sent > 0) {
            $this->info("Sent {$sent} promotional email(s).");
        }

        return self::SUCCESS;
    }
}
