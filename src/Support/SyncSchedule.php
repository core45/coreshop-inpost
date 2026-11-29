<?php

declare(strict_types=1);

namespace Core45\InPost\Support;

use Carbon\CarbonImmutable;
use Cron\CronExpression;

/**
 * The cron expression of the scheduled inpost:sync-points run, from config('inpost.sync.cron').
 */
final class SyncSchedule
{
    /** Daily at 03:00 (owner decision D2). */
    public const string DEFAULT_CRON = '0 3 * * *';

    public const string COMMAND = 'inpost:sync-points';

    /** Minutes before a crashed run's overlap lock expires, so one crash never skips a whole day. Well above the fetch deadline (inpost.points.deadline_seconds, 25 minutes by default). */
    public const int OVERLAP_LOCK_MINUTES = 180;

    public static function configuredIsValid(): bool
    {
        $configured = config('inpost.sync.cron');

        return is_string($configured) && CronExpression::isValidExpression(trim($configured));
    }

    /**
     * The configured expression, or DEFAULT_CRON when it is missing or invalid.
     */
    public static function cronExpression(): string
    {
        $configured = config('inpost.sync.cron');

        return self::configuredIsValid() && is_string($configured) ? trim($configured) : self::DEFAULT_CRON;
    }

    /**
     * Seconds between two consecutive scheduled runs after $from (86 400 for the daily default).
     */
    public static function intervalSeconds(?CarbonImmutable $from = null): int
    {
        $cron = new CronExpression(self::cronExpression());
        $next = $cron->getNextRunDate($from ?? CarbonImmutable::now());
        $afterNext = $cron->getNextRunDate($next);

        return max(60, $afterNext->getTimestamp() - $next->getTimestamp());
    }
}
