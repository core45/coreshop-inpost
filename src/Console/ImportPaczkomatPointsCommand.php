<?php

declare(strict_types=1);

namespace Core45\InPost\Console;

use Illuminate\Console\Command;

/**
 * @deprecated Use inpost:sync-points. Kept for one release so cron entries, deploy scripts and
 *             habits that call the old host command keep working.
 */
final class ImportPaczkomatPointsCommand extends Command
{
    protected $signature = 'coreshop:import-paczkomat-points
        {--min-ratio=0.5 : Passed to inpost:sync-points}
        {--force : Passed to inpost:sync-points}';

    protected $description = 'Deprecated alias of inpost:sync-points';

    public function handle(): int
    {
        $this->warn('coreshop:import-paczkomat-points is deprecated and will be removed in the next release; use inpost:sync-points.');

        return $this->call('inpost:sync-points', [
            '--min-ratio' => $this->option('min-ratio'),
            '--force' => (bool) $this->option('force'),
        ]);
    }
}
