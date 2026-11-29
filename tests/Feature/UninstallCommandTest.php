<?php

declare(strict_types=1);

use App\Models\Shipping;
use App\Services\Checkout\ShippingRateResolver;
use Core45\InPost\Handlers\InPostLockerHandler;
use Core45\InPost\Models\PaczkomatPoint;
use Illuminate\Support\Facades\DB;

/**
 * @return array<int, array{active: bool, handler: string|null}>
 */
function inPostUninstallRows(): array
{
    return DB::table('shippings')->orderBy('id')->get(['id', 'active', 'handler'])
        ->mapWithKeys(fn (object $row): array => [$row->id => ['active' => (bool) $row->active, 'handler' => $row->handler]])
        ->all();
}

it('deactivates and unbinds the locker rows, keeping points and other rows', function (): void {
    $locker = Shipping::factory()->withName('Paczkomat')->withHandler('inpost_locker')->create();
    $courier = Shipping::factory()->withName('Kurier')->create();
    PaczkomatPoint::factory()->count(3)->create();

    $this->artisan('inpost:uninstall')
        ->expectsOutputToContain("[done] Deactivated shippings row(s) {$locker->id}")
        ->assertSuccessful();

    expect(inPostUninstallRows())->toBe([
        $locker->id => ['active' => false, 'handler' => null],
        $courier->id => ['active' => true, 'handler' => null],
    ])->and(PaczkomatPoint::query()->count())->toBe(3);
});

it('updates through the model, so updated_at moves and the rate cache is dropped', function (): void {
    $locker = Shipping::factory()->withName('Paczkomat')->withHandler('inpost_locker')->create();
    DB::table('shippings')->where('id', $locker->id)->update(['updated_at' => '2020-01-01 00:00:00']);
    $resolver = app(ShippingRateResolver::class);
    $cache = new ReflectionProperty($resolver, 'ratesByZone');
    $cache->setValue($resolver, [1 => collect([5])]);
    $updates = 0;
    Shipping::updated(function () use (&$updates): void {
        $updates++;
    });

    $this->artisan('inpost:uninstall')->assertSuccessful();

    expect($cache->getValue($resolver))->toBe([])
        ->and($updates)->toBe(1)
        ->and(DB::table('shippings')->where('id', $locker->id)->value('updated_at'))->not->toBe('2020-01-01 00:00:00');
});

it('leaves no active unbound locker row behind for shipping:doctor to report', function (): void {
    Shipping::factory()->withName('Paczkomat')->withHandler('inpost_locker')->create();
    PaczkomatPoint::factory()->create();

    $this->artisan('inpost:uninstall')->assertSuccessful();

    $ids = array_map(fn ($check): string => $check->id, (new InPostLockerHandler)->diagnose());

    expect($ids)->not->toContain('inpost.locker_row_unbound');
});

it('writes nothing on a dry run', function (): void {
    $locker = Shipping::factory()->withName('Paczkomat')->withHandler('inpost_locker')->create();

    $this->artisan('inpost:uninstall', ['--dry-run' => true])
        ->expectsOutputToContain("[would] Deactivate shippings row(s) {$locker->id}")
        ->assertSuccessful();

    expect(inPostUninstallRows())->toBe([$locker->id => ['active' => true, 'handler' => 'inpost_locker']]);
});

it('reports already done when no row is bound', function (): void {
    Shipping::factory()->withName('Kurier')->create();

    $this->artisan('inpost:uninstall')->expectsOutputToContain('[already done]')->assertSuccessful();
});
