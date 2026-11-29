<?php

declare(strict_types=1);

namespace Core45\InPost\Console;

use Core45\InPost\Exceptions\PointsFetchFailed;
use Core45\InPost\Models\PaczkomatPoint;
use Core45\InPost\Points\PointsApiClient;
use Core45\InPost\Points\PointsSynchronizer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Refreshes paczkomat_points from the InPost points API.
 *
 * Fetches every page first; a failed, invalid or incomplete page, an empty list, a list with
 * no operating point, or one with far fewer operating points than are stored changes nothing
 * and exits non-zero, as does any error while writing. A complete list is upserted by point name in
 * one transaction; a stored point missing from it is deactivated only when it was missing on the
 * previous complete sync too. The table is never truncated, so row ids and the picker survive a bad run.
 */
final class SyncPointsCommand extends Command
{
    protected $signature = 'inpost:sync-points
        {--min-ratio=0.9 : Refuse when the fetched operating points are fewer than this share of the stored ones (0-1)}
        {--force : Apply the fetched list even when it is small}';

    protected $description = 'Sync InPost points (parcel lockers) from the InPost API; changes nothing unless the fetch is complete';

    public function handle(PointsApiClient $client, PointsSynchronizer $synchronizer): int
    {
        $minRatio = $this->option('min-ratio');

        if (!is_numeric($minRatio) || (float) $minRatio < 0 || (float) $minRatio > 1) {
            $this->error('--min-ratio must be a number from 0 to 1.');

            return self::INVALID;
        }

        try {
            $points = $client->fetchAll();
        } catch (PointsFetchFailed $exception) {
            return $this->refuse($exception->getMessage());
        }

        $fetched = count($points);

        if ($fetched === 0) {
            return $this->refuse('InPost returned 0 points.');
        }

        // Operating points on both sides: a list whose status field went missing or changed
        // shape has the usual size but would switch every locker off in one run.
        $fetchedOperating = count(array_filter(
            $points,
            static fn (array $point): bool => ($point['status'] ?? null) === PaczkomatPoint::STATUS_OPERATING,
        ));
        $operating = PaczkomatPoint::query()->operating()->count();

        if (!$this->option('force') && ($fetchedOperating === 0 || $fetchedOperating < $operating * (float) $minRatio)) {
            return $this->refuse("InPost returned {$fetchedOperating} operating points ({$fetched} in total), below {$minRatio} of the {$operating} operating points stored. Re-run with --force if this is expected.");
        }

        try {
            $result = $synchronizer->apply($points);
        } catch (Throwable $exception) {
            return $this->refuse('Writing the points failed ('.$exception::class.': '.$exception->getMessage().').');
        }

        $this->info(sprintf(
            'Synced %s InPost points: %s new, %s updated, %s marked non-operating, %s missing once (kept), %s skipped.',
            number_format($fetched, 0, ',', ' '),
            number_format($result['created'], 0, ',', ' '),
            number_format($result['updated'], 0, ',', ' '),
            number_format($result['deactivated'], 0, ',', ' '),
            number_format($result['missing'], 0, ',', ' '),
            number_format($result['skipped'], 0, ',', ' '),
        ));

        return self::SUCCESS;
    }

    private function refuse(string $reason): int
    {
        Log::warning('InPost points sync refused, stored points kept: '.$reason);
        $this->error($reason.' Stored points kept unchanged.');

        return self::FAILURE;
    }
}
