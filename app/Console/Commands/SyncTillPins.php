<?php

namespace App\Console\Commands;

use App\Services\Till\TillPinService;
use Illuminate\Console\Command;

class SyncTillPins extends Command
{
    protected $signature = 'till:sync-pins';

    protected $description = 'Find the till sale of each hamper ticket that has left the pinned list and mark its order paid';

    public function handle(TillPinService $till): int
    {
        $found = $till->sync();

        $this->info($found === 1 ? '1 pinned ticket found sold.' : "{$found} pinned tickets found sold.");

        return self::SUCCESS;
    }
}
