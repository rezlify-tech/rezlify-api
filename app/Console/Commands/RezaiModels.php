<?php

namespace App\Console\Commands;

use App\Services\Rezai\Llm;
use App\Services\Rezai\RezaiProblem;
use Illuminate\Console\Command;

class RezaiModels extends Command
{
    protected $signature = 'rezai:models';

    protected $description = 'List the AI models our keys can use';

    public function handle(): int
    {
        if (Llm::providers() === []) {
            $this->error('No AI keys are set.');

            return self::FAILURE;
        }
        foreach (Llm::providers() as $provider) {
            try {
                $this->info($provider);
                foreach (Llm::models($provider) as $name) {
                    $this->line("  {$provider}:{$name}");
                }
            } catch (RezaiProblem $e) {
                $this->error($e->getMessage());
            }
        }

        return self::SUCCESS;
    }
}
