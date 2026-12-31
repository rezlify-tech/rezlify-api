<?php

namespace App\Console\Commands;

use App\Services\Rezai\Photos;
use Illuminate\Console\Command;

class RezaiPhotos extends Command
{
    protected $signature = 'rezai:photos {words=hair salon}';

    protected $description = 'Check that Rezlify AI can fetch a stock photo';

    public function handle(): int
    {
        $got = Photos::get((string) $this->argument('words'));
        foreach ($got['why'] as $line) {
            $this->warn($line);
        }
        if ($got['body'] === null) {
            $this->error('No photo could be fetched.');

            return self::FAILURE;
        }
        $this->info("Photos work, from {$got['source']}.");

        return self::SUCCESS;
    }
}
