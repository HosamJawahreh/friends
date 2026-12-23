<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class MovieImportProcessProof extends Command
{
    protected $signature = 'friends:process-proof {seconds=3 : How long the process stays alive}';

    protected $description = 'Verify PHP CLI can complete a detached process after its launcher exits.';

    public function handle(): int
    {
        $seconds = max(1, min(30, (int) $this->argument('seconds')));
        $this->line('PROCESS_STARTED pid='.getmypid().' time='.now()->toIso8601String());
        sleep($seconds);
        $this->line('PROCESS_FINISHED pid='.getmypid().' time='.now()->toIso8601String());

        return self::SUCCESS;
    }
}
