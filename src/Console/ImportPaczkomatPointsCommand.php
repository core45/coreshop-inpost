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
        {--min-ratio= : Passed to inpost:sync-points; omitted, its own default applies}
        {--force : Passed to inpost:sync-points}';

    protected $description = 'Deprecated alias of inpost:sync-points';

    public function handle(): int
    {
        $this->warn('coreshop:import-paczkomat-points is deprecated and will be removed in the next release; use inpost:sync-points.');

        $arguments = ['--force' => (bool) $this->option('force')];

        $minRatio = $this->option('min-ratio');
        if ($minRatio !== null) {
            $arguments['--min-ratio'] = $minRatio;
        }

        return $this->call('inpost:sync-points', $arguments);
    }
}
