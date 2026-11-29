<?php

declare(strict_types=1);

use App\Models\Currency;
use App\Models\Shipping;
use Core45\InPost\Handlers\InPostLockerHandler;
use Core45\InPost\Models\PaczkomatPoint;
use Core45\Shipping\Contracts\ProvidesLegacyOrderData;
use Core45\Shipping\DeliveryPoint;
use Core45\Shipping\Doctor\DoctorCheck;
use Core45\Shipping\Doctor\DoctorSeverity;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * A throwaway host base path holding only $files (relative path => contents), so the leftover
 * checks never read this repository's own app/ and resources/.
 *
 * @param  array<string, string>  $files
 */
function inPostHostRoot(array $files = []): string
{
    $root = sys_get_temp_dir().'/inpost-doctor-'.getmypid().'-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($root);

    foreach ($files as $path => $contents) {
        File::ensureDirectoryExists(dirname($root.'/'.$path));
        File::put($root.'/'.$path, $contents);
    }

    return $root;
}

afterEach(function (): void {
    // This process's roots only, so a parallel test worker never deletes another's.
    foreach (glob(sys_get_temp_dir().'/inpost-doctor-'.getmypid().'-*', GLOB_ONLYDIR) ?: [] as $root) {
        File::deleteDirectory($root);
    }
});

/**
 * @return array<string, DoctorCheck>
 */
function inPostPackageChecks(?string $hostBasePath = null): array
{
    $byId = [];

    foreach (new InPostLockerHandler($hostBasePath ?? inPostHostRoot())->diagnose() as $check) {
        // The ShipX and Returns checks have their own tests (ShipX/ShipXDoctorTest.php, Returns/ReturnsDoctorTest.php).
        if (!str_starts_with($check->id, 'inpost.shipx_') && !str_starts_with($check->id, 'inpost.returns_')) {
            $byId[$check->id] = $check;
        }
    }

    return $byId;
}

it('describes a locker method that needs a point picked with the package picker', function (): void {
    $handler = new InPostLockerHandler;

    expect($handler->key())->toBe('inpost_locker')
        ->and($handler->label())->toBe('Paczkomat')
        ->and($handler->requiresDeliveryPoint())->toBeTrue()
        ->and($handler->pickerComponent())->toBe('inpost-locker-picker')
        ->and($handler->supportsCashOnDelivery())->toBeTrue();
});

it('resolves an operating point by its name into a delivery point snapshot', function (): void {
    PaczkomatPoint::factory()->create([
        'name' => 'KRA01M',
        'location_description' => ' Przy sklepie ',
        'address' => ['line1' => 'Wadowicka 4', 'line2' => '30-415 Kraków'],
        'city' => 'Kraków',
        'postcode' => '30-415',
    ]);

    expect((new InPostLockerHandler)->resolvePoint(' KRA01M '))->toEqual(new DeliveryPoint(
        handler: 'inpost_locker',
        code: 'KRA01M',
        label: 'Paczkomat KRA01M',
        addressLines: ['Wadowicka 4', '30-415 Kraków'],
        city: 'Kraków',
        postcode: '30-415',
        country: 'PL',
        meta: ['description' => 'Przy sklepie'],
    ));
});

it('falls back to address_details when the search columns are empty', function (): void {
    PaczkomatPoint::factory()->create([
        'name' => 'KRA01M',
        'city' => null,
        'postcode' => null,
        'address_details' => ['city' => 'Kraków', 'post_code' => '30-415'],
    ]);

    $point = (new InPostLockerHandler)->resolvePoint('KRA01M');

    expect($point?->city)->toBe('Kraków')
        ->and($point?->postcode)->toBe('30-415');
});

it('resolves no point for an unknown, blank or non-operating code', function (): void {
    PaczkomatPoint::factory()->nonOperating()->create(['name' => 'OFF01M']);

    $handler = new InPostLockerHandler;

    expect($handler->resolvePoint('OFF01M'))->toBeNull()
        ->and($handler->resolvePoint('NOPE01M'))->toBeNull()
        ->and($handler->resolvePoint('  '))->toBeNull();
});

it('leaves meta empty when the point has no location description', function (): void {
    PaczkomatPoint::factory()->create(['name' => 'KRA02M', 'location_description' => null]);

    expect((new InPostLockerHandler)->resolvePoint('KRA02M')?->meta)->toBe([]);
});

it('gives old order readers the whole paczkomat_points row under data paczkomat.delivery_point', function (): void {
    $row = PaczkomatPoint::factory()->nonOperating()->create(['name' => 'OLD01M']);
    $handler = new InPostLockerHandler;
    $point = static fn (string $code): DeliveryPoint => new DeliveryPoint('inpost_locker', $code, 'Paczkomat '.$code, ['Street 1'], 'Kraków', '30-001', 'PL');

    expect($handler)->toBeInstanceOf(ProvidesLegacyOrderData::class)
        ->and($handler->legacyOrderDataKey())->toBe('paczkomat')
        ->and($handler->legacyOrderData($point('OLD01M')))->toBe(['delivery_point' => $row->fresh()?->toArray()])
        ->and($handler->legacyOrderData($point('NOPE01M')))->toBeNull();
});

it('limits cash on delivery to the configured PLN amount and fails closed for other currencies', function (): void {
    $handler = new InPostLockerHandler;

    expect($handler->maxCashOnDeliveryAmount(new Currency(['code' => 'PLN'])))->toBe(500000);

    config(['inpost.cod.max_amount' => 123400]);

    expect($handler->maxCashOnDeliveryAmount(new Currency(['code' => 'pln'])))->toBe(123400)
        ->and($handler->maxCashOnDeliveryAmount(new Currency(['code' => 'EUR'])))->toBeNull();
});

it('falls back to the default limit for an empty, non-numeric, zero or negative configured amount', function (mixed $configured): void {
    config(['inpost.cod.max_amount' => $configured]);

    expect((new InPostLockerHandler)->maxCashOnDeliveryAmount(new Currency(['code' => 'PLN'])))->toBe(500000);
})->with(['empty string' => [''], 'null' => [null], 'text' => ['abc'], 'zero' => [0], 'negative' => [-5]]);

it('offers no cash on delivery while inpost.cod.enabled is off', function (): void {
    config(['inpost.cod.enabled' => false]);
    $handler = new InPostLockerHandler;

    expect($handler->supportsCashOnDelivery())->toBeFalse()
        ->and($handler->maxCashOnDeliveryAmount(new Currency(['code' => 'PLN'])))->toBeNull();
});

it('reports no problem when a row is bound, points exist and the last sync is recent', function (): void {
    Shipping::factory()->withName('Paczkomat')->withHandler('inpost_locker')->create();
    PaczkomatPoint::factory()->create();

    expect(inPostPackageChecks())->toBe([]);
});

it('errors on an active unbound row named Paczkomat and lists its id', function (): void {
    $unbound = Shipping::factory()->withName('Paczkomat InPost')->create(['active' => true, 'handler' => null]);
    Shipping::factory()->withName('Paczkomat')->withHandler('inpost_locker')->create();
    Shipping::factory()->withName('Paczkomat old')->create(['active' => false, 'handler' => null]);
    PaczkomatPoint::factory()->create();

    $checks = inPostPackageChecks();

    expect(array_keys($checks))->toBe(['inpost.locker_row_unbound'])
        ->and($checks['inpost.locker_row_unbound']->severity)->toBe(DoctorSeverity::Error)
        ->and($checks['inpost.locker_row_unbound']->message)->toContain('ids '.$unbound->id.'.')
        ->and($checks['inpost.locker_row_unbound']->fix)->toContain('inpost:install --shipping-id=N');
});

it('warns when no row is bound and when there are no operating points', function (): void {
    Shipping::factory()->withName('Courier')->create();
    PaczkomatPoint::factory()->nonOperating()->create();

    $checks = inPostPackageChecks();

    expect($checks)->toHaveKeys(['inpost.no_bound_row', 'inpost.points_empty'])
        ->and($checks['inpost.no_bound_row']->severity)->toBe(DoctorSeverity::Warning)
        ->and($checks['inpost.points_empty']->severity)->toBe(DoctorSeverity::Warning);
});

it('warns when the last successful sync is older than twice the schedule interval', function (string $cron, int $hoursAgo, bool $stale): void {
    config(['inpost.sync.cron' => $cron]);
    Shipping::factory()->withName('Paczkomat')->withHandler('inpost_locker')->create();
    PaczkomatPoint::factory()->create();
    PaczkomatPoint::query()->update(['updated_at' => now()->subHours($hoursAgo)]);

    $checks = inPostPackageChecks();

    expect(array_key_exists('inpost.sync_stale', $checks))->toBe($stale);

    if ($stale) {
        expect($checks['inpost.sync_stale']->severity)->toBe(DoctorSeverity::Warning);
    }
})->with([
    'daily, synced 47 hours ago' => ['0 3 * * *', 47, false],
    'daily, synced 49 hours ago' => ['0 3 * * *', 49, true],
    'hourly, synced 3 hours ago' => ['0 * * * *', 3, true],
]);

it('warns about an invalid sync cron expression', function (): void {
    config(['inpost.sync.cron' => 'nightly']);
    Shipping::factory()->withName('Paczkomat')->withHandler('inpost_locker')->create();
    PaczkomatPoint::factory()->create();

    expect(inPostPackageChecks())->toHaveKey('inpost.sync_cron_invalid');
});

it('errors while the host still has App\\Models\\PaczkomatPoint, listing every file', function (): void {
    Shipping::factory()->withName('Paczkomat')->withHandler('inpost_locker')->create();
    PaczkomatPoint::factory()->create();
    $root = inPostHostRoot([
        'app/Models/PaczkomatPoint.php' => "<?php\n\nnamespace App\\Models;\n\nclass PaczkomatPoint {}\n",
        'app/Services/LockerExport.php' => "<?php\n\nuse App\\Models\\PaczkomatPoint;\n",
        'database/factories/PaczkomatPointFactory.php' => "<?php\n\n/** @extends Factory<\\App\\Models\\PaczkomatPoint> */\n",
        'app/Services/Unrelated.php' => "<?php\n\nuse Core45\\InPost\\Models\\PaczkomatPoint;\n",
    ]);

    $checks = inPostPackageChecks($root);

    expect(array_keys($checks))->toBe(['inpost.host_model_leftover'])
        ->and($checks['inpost.host_model_leftover']->severity)->toBe(DoctorSeverity::Error)
        ->and($checks['inpost.host_model_leftover']->file)->toBe('app/Models/PaczkomatPoint.php')
        ->and($checks['inpost.host_model_leftover']->message)->toContain('app/Models/PaczkomatPoint.php')
        ->and($checks['inpost.host_model_leftover']->message)->toContain('app/Services/LockerExport.php')
        ->and($checks['inpost.host_model_leftover']->message)->toContain('database/factories/PaczkomatPointFactory.php')
        ->and($checks['inpost.host_model_leftover']->message)->not->toContain('Unrelated.php')
        ->and($checks['inpost.host_model_leftover']->fix)->toContain(PaczkomatPoint::class);
});

it('errors while the host still has the old paczkomat-delivery-point-search picker, by file name or by use', function (): void {
    Shipping::factory()->withName('Paczkomat')->withHandler('inpost_locker')->create();
    PaczkomatPoint::factory()->create();
    $root = inPostHostRoot([
        'app/Livewire/Front/PaczkomatDeliveryPointSearch.php' => "<?php\n\nnamespace App\\Livewire\\Front;\n\nclass PaczkomatDeliveryPointSearch {}\n",
        'resources/views/livewire/front/paczkomat-delivery-point-search.blade.php' => '<div></div>',
        'resources/views/cart.blade.php' => "@livewire('front.paczkomat-delivery-point-search')",
        'resources/views/other.blade.php' => '<livewire:inpost-locker-picker />',
    ]);

    $checks = inPostPackageChecks($root);

    expect(array_keys($checks))->toBe(['inpost.host_picker_leftover'])
        ->and($checks['inpost.host_picker_leftover']->severity)->toBe(DoctorSeverity::Error)
        ->and($checks['inpost.host_picker_leftover']->message)->toContain('app/Livewire/Front/PaczkomatDeliveryPointSearch.php')
        ->and($checks['inpost.host_picker_leftover']->message)->toContain('resources/views/livewire/front/paczkomat-delivery-point-search.blade.php')
        ->and($checks['inpost.host_picker_leftover']->message)->toContain('resources/views/cart.blade.php')
        ->and($checks['inpost.host_picker_leftover']->message)->not->toContain('other.blade.php')
        ->and($checks['inpost.host_picker_leftover']->fix)->toContain('inpost-locker-picker');
});

it('still reports host leftovers when the database checks cannot run', function (): void {
    Schema::table('paczkomat_points', static function ($table): void {
        $table->dropColumn('city');
    });

    $checks = inPostPackageChecks(inPostHostRoot(['app/Models/PaczkomatPoint.php' => '<?php']));

    expect(array_keys($checks))->toBe(['inpost.diagnose_failed', 'inpost.host_model_leftover']);
});

it('returns an error check instead of throwing when the search columns are missing', function (): void {
    Schema::table('paczkomat_points', static function ($table): void {
        $table->dropColumn('city');
    });

    $checks = inPostPackageChecks();

    expect(array_keys($checks))->toBe(['inpost.diagnose_failed'])
        ->and($checks['inpost.diagnose_failed']->severity)->toBe(DoctorSeverity::Error);
});
