<?php

declare(strict_types=1);

use Core45\InPost\Models\PaczkomatPoint;
use Core45\InPost\Points\PointsSynchronizer;
use Core45\InPost\Tests\Feature\InPostPointsApi;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Sleep::fake();
    config(['inpost.points.retries' => 0]);
});

/**
 * @return array<string, string>
 */
function inPostSyncStatuses(): array
{
    return PaczkomatPoint::query()->orderBy('name')->pluck('status', 'name')->all();
}

it('stores every point of a complete fetch with the search columns filled from address_details', function (): void {
    InPostPointsApi::fake([1 => InPostPointsApi::page(['KRA01M', 'KRA02M'], 2), 2 => InPostPointsApi::page(['WAW01M'], 2)]);

    $this->artisan('inpost:sync-points')
        ->expectsOutputToContain('Synced 3 InPost points: 3 new, 0 updated, 0 marked non-operating, 0 missing once (kept), 0 skipped.')
        ->assertSuccessful();

    $point = PaczkomatPoint::query()->where('name', 'KRA01M')->firstOrFail();

    expect(inPostSyncStatuses())->toBe(['KRA01M' => 'Operating', 'KRA02M' => 'Operating', 'WAW01M' => 'Operating'])
        ->and($point->city)->toBe('Kraków')
        ->and($point->postcode)->toBe('30-415')
        ->and($point->street)->toBe('Wadowicka 4')
        ->and($point->address)->toBe(['line1' => 'Wadowicka 4', 'line2' => '30-415 Kraków'])
        ->and($point->type)->toBe(['parcel_locker']);
});

it('asks for pages of the configured size and clamps it to the API maximum of 500', function (): void {
    config(['inpost.points.per_page' => 9999]);
    InPostPointsApi::fake([1 => InPostPointsApi::page(['KRA01M'])]);

    $this->artisan('inpost:sync-points')->assertSuccessful();

    Http::assertSent(static fn (Request $request): bool => str_starts_with($request->url(), 'https://api-pl-points.easypack24.net/v1/points?')
        && $request['page'] === 1
        && $request['per_page'] === 500);
});

it('keeps the row id of an existing point and updates its data', function (): void {
    $existing = PaczkomatPoint::factory()->nonOperating()->create(['name' => 'KRA01M', 'city' => 'Old']);
    InPostPointsApi::fake([1 => InPostPointsApi::page(['KRA01M', 'KRA02M'])]);

    $this->artisan('inpost:sync-points', ['--force' => true])
        ->expectsOutputToContain('2 InPost points: 1 new, 1 updated')
        ->assertSuccessful();

    $updated = PaczkomatPoint::query()->where('name', 'KRA01M')->firstOrFail();

    expect($updated->id)->toBe($existing->id)
        ->and($updated->status)->toBe('Operating')
        ->and($updated->city)->toBe('Kraków');
});

it('marks a point non-operating only when it is missing on two consecutive syncs, and never deletes it', function (): void {
    $vanished = PaczkomatPoint::factory()->create(['name' => 'ZZZ99M']);
    InPostPointsApi::fake([1 => InPostPointsApi::page(['KRA01M'])]);

    $this->artisan('inpost:sync-points', ['--force' => true])
        ->expectsOutputToContain('0 marked non-operating, 1 missing once')
        ->assertSuccessful();

    $afterFirst = PaczkomatPoint::query()->whereKey($vanished->id)->firstOrFail();

    expect($afterFirst->status)->toBe(PaczkomatPoint::STATUS_OPERATING)
        ->and($afterFirst->missing_since)->not->toBeNull();

    $this->artisan('inpost:sync-points', ['--force' => true])
        ->expectsOutputToContain('1 marked non-operating')
        ->assertSuccessful();

    expect(PaczkomatPoint::query()->whereKey($vanished->id)->value('status'))->toBe(PaczkomatPoint::STATUS_NON_OPERATING)
        ->and(PaczkomatPoint::query()->operating()->pluck('name')->all())->toBe(['KRA01M']);
});

it('forgets a first miss when the point is listed again', function (): void {
    $point = PaczkomatPoint::factory()->create(['name' => 'ZZZ99M', 'missing_since' => now()->subDay()]);
    InPostPointsApi::fake([1 => InPostPointsApi::page(['KRA01M', 'ZZZ99M'])]);

    $this->artisan('inpost:sync-points')->assertSuccessful();

    expect(PaczkomatPoint::query()->whereKey($point->id)->value('missing_since'))->toBeNull()
        ->and(PaczkomatPoint::query()->whereKey($point->id)->value('status'))->toBe(PaczkomatPoint::STATUS_OPERATING);
});

it('compares stored and fetched names case-insensitively, so a re-cased code is not a vanished point', function (): void {
    PaczkomatPoint::factory()->create(['name' => 'kra01m', 'missing_since' => now()->subDay()]);
    InPostPointsApi::fake([1 => InPostPointsApi::page(['KRA01M'])]);

    $this->artisan('inpost:sync-points', ['--force' => true])
        ->expectsOutputToContain('0 marked non-operating, 0 missing once')
        ->assertSuccessful();

    expect(PaczkomatPoint::query()->where('name', 'kra01m')->value('status'))->toBe(PaczkomatPoint::STATUS_OPERATING);
});

it('refetches once when fewer points arrived than the API reports, and uses the complete second pass', function (): void {
    $calls = 0;
    Http::fake(function () use (&$calls) {
        $calls++;
        $names = $calls === 1 ? ['KRA01M'] : ['KRA01M', 'KRA02M'];

        return Http::response([...InPostPointsApi::page($names), 'count' => 2]);
    });

    $this->artisan('inpost:sync-points')->assertSuccessful();

    expect($calls)->toBe(2)
        ->and(PaczkomatPoint::query()->operating()->count())->toBe(2);
});

it('gives up on a fetch that runs past the overall deadline', function (): void {
    config(['inpost.points.deadline_seconds' => 1]);
    $page = 0;
    Http::fake(function () use (&$page) {
        $page++;
        usleep(1_100_000);

        return Http::response(InPostPointsApi::page(['A'.$page.'M', 'B'.$page.'M'], 3));
    });
    Log::spy();

    $this->artisan('inpost:sync-points')
        ->expectsOutputToContain('deadline')
        ->assertFailed();

    expect(PaczkomatPoint::query()->count())->toBe(0);
});

it('stores a point whose address fields are not arrays as null instead of a scalar', function (): void {
    InPostPointsApi::fake([1 => InPostPointsApi::page([InPostPointsApi::item('KRA01M', ['address' => 'abc', 'address_details' => 'xyz', 'type' => 5])])]);

    $this->artisan('inpost:sync-points')->assertSuccessful();

    $point = PaczkomatPoint::query()->where('name', 'KRA01M')->firstOrFail();

    expect($point->getRawOriginal('address'))->toBeNull()
        ->and($point->getRawOriginal('address_details'))->toBeNull()
        ->and($point->getRawOriginal('type'))->toBeNull()
        ->and($point->city)->toBeNull()
        ->and($point->addressLines())->toBe([]);
});

it('truncates over-long values, scrubs invalid UTF-8 and skips an invalid name when written directly', function (): void {
    $points = [
        'KRA01M' => InPostPointsApi::item('KRA01M', [
            'location_type' => str_repeat('x', 400),
            'location_description' => "bad \xB1\x31 text",
            'address' => ['line1' => "Stra\xB1se 1", 'line2' => 'ok'],
            'address_details' => ['city' => str_repeat('ń', 400), 'street' => "St\xB1r", 'post_code' => '30-415'],
        ]),
        "BAD\xB1M" => InPostPointsApi::item('BAD'),
        str_repeat('N', 300) => InPostPointsApi::item('LONG'),
    ];

    $result = app(PointsSynchronizer::class)->apply($points);

    $point = PaczkomatPoint::query()->where('name', 'KRA01M')->firstOrFail();

    expect($result['skipped'])->toBe(2)
        ->and($points)->toBe([])
        ->and(PaczkomatPoint::query()->count())->toBe(1)
        ->and(mb_strlen((string) $point->location_type))->toBe(255)
        ->and(mb_check_encoding((string) $point->location_description, 'UTF-8'))->toBeTrue()
        ->and(mb_strlen((string) $point->city))->toBe(255)
        ->and(mb_check_encoding((string) $point->street, 'UTF-8'))->toBeTrue()
        ->and($point->address)->toBeArray();
});

it('skips a point with an over-long name when it stays within the 1 percent allowance', function (): void {
    $names = array_map(static fn (int $i): string => sprintf('PNT%03dM', $i), range(1, 200));
    InPostPointsApi::fake([1 => InPostPointsApi::page([...$names, InPostPointsApi::item(str_repeat('N', 300))])]);

    $this->artisan('inpost:sync-points')->assertSuccessful();

    expect(PaczkomatPoint::query()->count())->toBe(200);
});

it('refuses a list where too many points have an over-long name', function (): void {
    InPostPointsApi::fake([1 => InPostPointsApi::page(['KRA01M', InPostPointsApi::item(str_repeat('N', 300))])]);

    $this->artisan('inpost:sync-points')
        ->expectsOutputToContain('1 of 2 items have no usable name')
        ->assertFailed();

    expect(PaczkomatPoint::query()->count())->toBe(0);
});

it('turns a failure while writing into a logged refusal, not a stack trace', function (): void {
    InPostPointsApi::fake([1 => InPostPointsApi::page(['KRA01M'])]);
    Schema::table('paczkomat_points', static function ($table): void {
        $table->dropColumn('city');
    });
    Log::spy();

    $this->artisan('inpost:sync-points')
        ->expectsOutputToContain('Writing the points failed')
        ->assertFailed();

    Log::shouldHaveReceived('warning')->once();
});

it('gives a vanished point its API status back when it reappears', function (): void {
    PaczkomatPoint::factory()->nonOperating()->create(['name' => 'KRA01M']);
    InPostPointsApi::fake([1 => InPostPointsApi::page(['KRA01M'])]);

    $this->artisan('inpost:sync-points')->assertSuccessful();

    expect(PaczkomatPoint::query()->operating()->pluck('name')->all())->toBe(['KRA01M']);
});

it('changes nothing and fails when a later page fails', function (mixed $failure): void {
    PaczkomatPoint::factory()->create(['name' => 'OLD01M']);
    $before = inPostSyncStatuses();
    Log::spy();
    InPostPointsApi::fake([1 => InPostPointsApi::page(['KRA01M'], 2), 2 => $failure]);

    $this->artisan('inpost:sync-points')
        ->expectsOutputToContain('Stored points kept unchanged.')
        ->assertFailed();

    expect(inPostSyncStatuses())->toBe($before);
    Log::shouldHaveReceived('warning')->once();
})->with([
    'server error' => [500],
    'connection failure' => ['connection'],
    'items missing' => [['total_pages' => 2]],
    'items not a list' => [['total_pages' => 2, 'items' => ['a' => []]]],
    'total pages missing' => [['items' => []]],
]);

it('refuses a partial list that only looks complete', function (array $pages, string $reason): void {
    PaczkomatPoint::factory()->create(['name' => 'OLD01M']);
    $before = inPostSyncStatuses();
    InPostPointsApi::fake($pages);

    $this->artisan('inpost:sync-points', ['--force' => true])
        ->expectsOutputToContain($reason)
        ->assertFailed();

    expect(inPostSyncStatuses())->toBe($before);
})->with([
    'total pages changed during the fetch' => [
        [1 => InPostPointsApi::page(['KRA01M', 'KRA02M'], 2), 2 => InPostPointsApi::page(['WAW01M'], 3)],
        'total_pages changed from 2 to 3 on page 2',
    ],
    'a middle page shorter than page 1' => [
        [1 => InPostPointsApi::page(['KRA01M', 'KRA02M'], 3), 2 => InPostPointsApi::page(['WAW01M'], 3), 3 => InPostPointsApi::page(['GDA01M'], 3)],
        'page 2 of 3 has 1 items, page 1 had 2',
    ],
    'an empty last page' => [
        [1 => InPostPointsApi::page(['KRA01M'], 2), 2 => InPostPointsApi::page([], 2)],
        'page 2 of 2 has 0 items',
    ],
    'items without a usable name' => [
        [1 => InPostPointsApi::page(['KRA01M', InPostPointsApi::item('', ['name' => null])])],
        '1 of 2 items have no usable name',
    ],
    'fewer points than the API reports' => [
        [1 => [...InPostPointsApi::page(['KRA01M', 'KRA02M']), 'count' => 5]],
        '2 points arrived, the API reports 5',
    ],
]);

it('accepts a list that matches the count the API reports', function (): void {
    InPostPointsApi::fake([1 => [...InPostPointsApi::page(['KRA01M', 'KRA02M']), 'count' => 2]]);

    $this->artisan('inpost:sync-points')->assertSuccessful();

    expect(PaczkomatPoint::query()->operating()->count())->toBe(2);
});

it('refuses a list whose points lost their operating status, so one run cannot switch every locker off', function (mixed $status): void {
    PaczkomatPoint::factory()->create(['name' => 'KRA01M']);
    PaczkomatPoint::factory()->create(['name' => 'KRA02M']);
    InPostPointsApi::fake([1 => InPostPointsApi::page([
        InPostPointsApi::item('KRA01M', ['status' => $status]),
        InPostPointsApi::item('KRA02M', ['status' => $status]),
    ])]);

    $this->artisan('inpost:sync-points')
        ->expectsOutputToContain('InPost returned 0 operating points (2 in total)')
        ->assertFailed();

    expect(PaczkomatPoint::query()->operating()->count())->toBe(2);
})->with(['missing' => [null], 'renamed' => ['operating'], 'all non-operating' => ['NonOperating']]);

it('retries a failed request before giving up', function (): void {
    config(['inpost.points.retries' => 1]);
    Http::fakeSequence()->push('busy', 503)->push(InPostPointsApi::page(['KRA01M']));

    $this->artisan('inpost:sync-points')->assertSuccessful();

    expect(PaczkomatPoint::query()->operating()->count())->toBe(1);
});

it('refuses an empty list', function (): void {
    PaczkomatPoint::factory()->count(2)->create();
    InPostPointsApi::fake([1 => ['total_pages' => 0, 'items' => []]]);

    $this->artisan('inpost:sync-points')->expectsOutputToContain('InPost returned 0 points.')->assertFailed();

    expect(PaczkomatPoint::query()->operating()->count())->toBe(2);
});

it('refuses a list much smaller than the operating points stored, unless forced', function (): void {
    PaczkomatPoint::factory()->count(10)->create(['missing_since' => now()->subDay()]);
    InPostPointsApi::fake([1 => InPostPointsApi::page(['KRA01M', 'KRA02M'])]);

    $this->artisan('inpost:sync-points')->assertFailed();

    expect(PaczkomatPoint::query()->operating()->count())->toBe(10);

    $this->artisan('inpost:sync-points', ['--force' => true])->assertSuccessful();

    expect(PaczkomatPoint::query()->operating()->count())->toBe(2)
        ->and(PaczkomatPoint::query()->count())->toBe(12);
});

it('measures the ratio against operating points, so stored non-operating rows never block a normal sync', function (): void {
    PaczkomatPoint::factory()->count(20)->nonOperating()->create();
    PaczkomatPoint::factory()->create(['name' => 'KRA01M']);
    InPostPointsApi::fake([1 => InPostPointsApi::page(['KRA01M', 'KRA02M'])]);

    $this->artisan('inpost:sync-points')->assertSuccessful();

    expect(PaczkomatPoint::query()->operating()->count())->toBe(2);
});

it('rejects a min ratio outside 0 to 1 before calling the API', function (): void {
    $this->artisan('inpost:sync-points', ['--min-ratio' => '2'])->assertExitCode(2);

    Http::assertNothingSent();
});
