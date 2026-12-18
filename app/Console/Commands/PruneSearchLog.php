<?php

namespace App\Console\Commands;

use App\Services\Catalog\SearchLog;
use Illuminate\Console\Command;

class PruneSearchLog extends Command
{
    protected $signature = 'search:prune';

    protected $description = 'Delete search-log terms nobody has searched for in '.SearchLog::KEEP_DAYS.' days';

    public function handle(SearchLog $log): int
    {
        $removed = $log->prune();
        $this->info("Removed {$removed} old search term(s).");

        return self::SUCCESS;
    }
}
