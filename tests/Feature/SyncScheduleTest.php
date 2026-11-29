<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Core45\InPost\InPostServiceProvider;
use Core45\InPost\Support\SyncSchedule;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

function inPostSyncEvent(Schedule $schedule): ?Event
{
    return collect($schedule->events())->first(fn (Event $event): bool => str_contains((string) $event->command, 'inpost:sync-points'));
}

function inPostScheduleWith(mixed $cron): ?Event
{
    config(['inpost.sync.cron' => $cron]);
    $schedule = new Schedule;
    app()->getProvider(InPostServiceProvider::class)->scheduleSync($schedule);

    return inPostSyncEvent($schedule);
}

it('schedules inpost:sync-points daily at 03:00 with a short overlap lock by default', function (): void {
    $event = inPostSyncEvent(app(Schedule::class));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 3 * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(180);
});

it('takes the schedule from INPOST_SYNC_CRON and falls back to the default for an invalid value', function (mixed $configured, string $expected): void {
    expect(inPostScheduleWith($configured)?->expression)->toBe($expected);
})->with([
    'custom' => ['15 4 * * 1', '15 4 * * 1'],
    'padded' => ['  30 2 * * *  ', '30 2 * * *'],
    'garbage' => ['every night', '0 3 * * *'],
    'empty' => ['', '0 3 * * *'],
    'null' => [null, '0 3 * * *'],
]);

it('skips the run while INPOST_SYNC_ENABLED is false', function (): void {
    $event = inPostSyncEvent(app(Schedule::class));

    config(['inpost.sync.enabled' => false]);
    expect($event->filtersPass(app()))->toBeFalse();

    config(['inpost.sync.enabled' => true]);
    expect($event->filtersPass(app()))->toBeTrue();
});

it('measures the interval between two scheduled runs', function (string $cron, int $seconds): void {
    config(['inpost.sync.cron' => $cron]);

    expect(SyncSchedule::intervalSeconds(CarbonImmutable::parse('2026-11-28 12:00:00')))->toBe($seconds);
})->with([
    'daily' => ['0 3 * * *', 86400],
    'hourly' => ['0 * * * *', 3600],
    'weekly' => ['30 3 * * 0', 604800],
]);
