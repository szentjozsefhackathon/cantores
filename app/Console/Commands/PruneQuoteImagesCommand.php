<?php

namespace App\Console\Commands;

use App\Services\QuoteImageStore;
use Illuminate\Console\Command;

/**
 * Sweeps up the quote pictures that no booklet and no deck shows any more.
 */
class PruneQuoteImagesCommand extends Command
{
    protected $signature = 'cantores:prune-quote-images
                            {--dry-run : Show what would be pruned without making changes}';

    protected $description = 'Delete uploaded quote pictures that no booklet or projection uses';

    public function handle(QuoteImageStore $images): int
    {
        $unused = $images->unused();
        $count = count($unused);

        if ($this->option('dry-run')) {
            $this->info("Would delete {$count} unused picture(s).");

            return self::SUCCESS;
        }

        $images->delete($unused);

        $this->info("Deleted {$count} unused picture(s).");

        return self::SUCCESS;
    }
}
