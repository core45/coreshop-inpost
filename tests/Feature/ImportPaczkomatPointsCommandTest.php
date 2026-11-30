<?php

declare(strict_types=1);

use Core45\InPost\Models\PaczkomatPoint;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/*
 * coreshop:import-paczkomat-points is now a deprecated alias of inpost:sync-points from
 * core45/coreshop-inpost (tests/Feature/SyncPointsCommandTest.php covers the
 * sync itself). These cases pin that the alias keeps the old command's guarantees.
 */

/**
 * @return array<string, mixed>
 */
function inpostItem(string $name): array
{
    return array_merge(
        PaczkomatPoint::factory()->make(['name' => $name])->toArray(),
        ['location_description_1' => null, 'location_description_2' => null],
    );
}

/**
 * @param  list<string>  $names
 * @return array<string, mixed>
 */
function inpostPage(array $names, int $totalPages = 1): array
{
    return ['total_pages' => $totalPages, 'items' => array_map(inpostItem(...), $names)];
}

beforeEach(function (): void {
    Http::preventStrayRequests();
    Sleep::fake();
    config(['inpost.points.retries' => 0]);
});

it('syncs the points through the deprecated alias and says so', function (): void {
    PaczkomatPoint::factory()->count(2)->create(['missing_since' => now()->subDay()]);
    Http::fake(['*' => Http::response(inpostPage(['AAA01M', 'AAA02M', 'AAA03M']))]);

    $this->artisan('coreshop:import-paczkomat-points')
        ->expectsOutputToContain('deprecated')
        ->assertSuccessful();

    expect(PaczkomatPoint::query()->operating()->orderBy('name')->pluck('name')->all())->toBe(['AAA01M', 'AAA02M', 'AAA03M'])
        ->and(PaczkomatPoint::query()->where('name', 'AAA01M')->first()->location)->toBeArray();
});

it('keeps ids of existing points, marks vanished ones non-operating and inserts new ones', function (): void {
    $kept = PaczkomatPoint::factory()->create(['name' => 'AAA01M', 'status' => 'Disabled']);
    $vanished = PaczkomatPoint::factory()->create(['name' => 'ZZZ99M', 'missing_since' => now()->subDay()]);
    Http::fake(['*' => Http::response(inpostPage(['AAA01M', 'AAA02M']))]);

    $this->artisan('coreshop:import-paczkomat-points', ['--force' => true])->assertSuccessful();

    expect(PaczkomatPoint::query()->where('name', 'AAA01M')->value('id'))->toBe($kept->id)
        ->and(PaczkomatPoint::query()->where('name', 'AAA01M')->value('status'))->toBe('Operating')
        ->and(PaczkomatPoint::query()->operating()->whereKey($vanished->id)->exists())->toBeFalse()
        ->and(PaczkomatPoint::query()->whereKey($vanished->id)->exists())->toBeTrue()
        ->and(PaczkomatPoint::query()->where('name', 'AAA02M')->exists())->toBeTrue()
        ->and(PaczkomatPoint::query()->operating()->count())->toBe(2);
});

it('keeps the old rows and fails when the API fails', function (): void {
    PaczkomatPoint::factory()->count(3)->create();
    Log::spy();
    Http::fake(['*' => Http::response('boom', 500)]);

    $this->artisan('coreshop:import-paczkomat-points')->assertFailed();

    expect(PaczkomatPoint::query()->operating()->count())->toBe(3);
    Log::shouldHaveReceived('warning')->once();
});

it('keeps the old rows when a later page fails', function (): void {
    PaczkomatPoint::factory()->count(3)->create();
    Http::fake(['*page=1&*' => Http::response(inpostPage(['AAA01M'], 2)), '*' => Http::response('boom', 500)]);

    $this->artisan('coreshop:import-paczkomat-points')->assertFailed();

    expect(PaczkomatPoint::query()->operating()->count())->toBe(3)
        ->and(PaczkomatPoint::query()->where('name', 'AAA01M')->exists())->toBeFalse();
});

it('keeps the old rows when the API returns no points', function (): void {
    PaczkomatPoint::factory()->count(3)->create();
    Http::fake(['*' => Http::response(['total_pages' => 0, 'items' => []])]);

    $this->artisan('coreshop:import-paczkomat-points')->assertFailed();

    expect(PaczkomatPoint::query()->operating()->count())->toBe(3);
});

it('keeps the old rows when the fetched set is below the min ratio', function (): void {
    PaczkomatPoint::factory()->count(10)->create();
    Http::fake(['*' => Http::response(inpostPage(['AAA01M', 'AAA02M']))]);

    $this->artisan('coreshop:import-paczkomat-points')->assertFailed();

    expect(PaczkomatPoint::query()->operating()->count())->toBe(10);
});

it('uses the sync command default min ratio of 0.9, refusing a list that shrank by a fifth', function (): void {
    PaczkomatPoint::factory()->count(10)->create();
    Http::fake(['*' => Http::response(inpostPage(['AAA01M', 'AAA02M', 'AAA03M', 'AAA04M', 'AAA05M', 'AAA06M', 'AAA07M', 'AAA08M']))]);

    $this->artisan('coreshop:import-paczkomat-points')->assertFailed();

    expect(PaczkomatPoint::query()->operating()->count())->toBe(10);
});

it('passes an explicit min ratio on to the sync command', function (): void {
    PaczkomatPoint::factory()->count(10)->create(['missing_since' => now()->subDay()]);
    Http::fake(['*' => Http::response(inpostPage(['AAA01M', 'AAA02M', 'AAA03M', 'AAA04M', 'AAA05M', 'AAA06M', 'AAA07M', 'AAA08M']))]);

    $this->artisan('coreshop:import-paczkomat-points', ['--min-ratio' => '0.5'])->assertSuccessful();

    expect(PaczkomatPoint::query()->operating()->count())->toBe(8);
});

it('applies a small set when forced, keeping the vanished rows as non-operating', function (): void {
    PaczkomatPoint::factory()->count(10)->create(['missing_since' => now()->subDay()]);
    Http::fake(['*' => Http::response(inpostPage(['AAA01M', 'AAA02M']))]);

    $this->artisan('coreshop:import-paczkomat-points', ['--force' => true])->assertSuccessful();

    expect(PaczkomatPoint::query()->operating()->count())->toBe(2)
        ->and(PaczkomatPoint::query()->count())->toBe(12);
});

it('is no longer scheduled itself: the package schedules inpost:sync-points daily at 03:00 instead', function (): void {
    $events = collect(app(Schedule::class)->events());
    $sync = $events->first(fn (Event $event): bool => str_contains((string) $event->command, 'inpost:sync-points'));

    expect($events->contains(fn (Event $event): bool => str_contains((string) $event->command, 'coreshop:import-paczkomat-points')))->toBeFalse()
        ->and($sync)->not->toBeNull()
        ->and($sync->expression)->toBe('0 3 * * *')
        ->and($sync->withoutOverlapping)->toBeTrue();
});
