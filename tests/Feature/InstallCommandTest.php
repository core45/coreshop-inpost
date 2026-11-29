<?php

declare(strict_types=1);

use App\Models\Shipping;
use Core45\InPost\Models\PaczkomatPoint;
use Core45\InPost\Tests\Feature\InPostPointsApi;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Sleep::fake();
    config(['inpost.points.retries' => 0]);
});

/**
 * @return array<int, string|null>
 */
function inPostInstallHandlers(): array
{
    return DB::table('shippings')->orderBy('id')->pluck('handler', 'id')->all();
}

it('lists the rows and proposes candidates on a dry run without changing anything', function (): void {
    $locker = Shipping::factory()->withName('Paczkomat')->create();
    $courier = Shipping::factory()->withName('Kurier')->create();

    $this->artisan('inpost:install', ['--dry-run' => true])
        ->expectsOutputToContain('Dry run')
        ->expectsTable(['id', 'name', 'handler', 'active'], [
            [$locker->id, 'Paczkomat', '-', 'yes'],
            [$courier->id, 'Kurier', '-', 'yes'],
        ])
        ->expectsOutputToContain('Rows named like a locker method: '.$locker->id.'.')
        ->expectsOutputToContain('[would] Run the first points sync')
        ->assertSuccessful();

    expect(inPostInstallHandlers())->toBe([$locker->id => null, $courier->id => null])
        ->and(PaczkomatPoint::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('never guesses the row: without --shipping-id or --create it stops', function (): void {
    $locker = Shipping::factory()->withName('Paczkomat')->create();

    $this->artisan('inpost:install')
        ->expectsOutputToContain('--shipping-id=N')
        ->assertFailed();

    expect(inPostInstallHandlers())->toBe([$locker->id => null]);
    Http::assertNothingSent();
});

it('binds the chosen row, runs the first sync, and reports already done on a second run', function (): void {
    $locker = Shipping::factory()->withName('Paczkomat')->create();
    InPostPointsApi::fake([1 => InPostPointsApi::page(['KRA01M', 'KRA02M'])]);

    $this->artisan('inpost:install', ['--shipping-id' => (string) $locker->id])
        ->expectsOutputToContain("[done] Bound shippings row {$locker->id}")
        ->expectsOutputToContain('Synced 2 InPost points')
        ->expectsOutputToContain('php artisan shipping:doctor')
        ->assertSuccessful();

    expect(inPostInstallHandlers())->toBe([$locker->id => 'inpost_locker'])
        ->and(PaczkomatPoint::query()->operating()->count())->toBe(2);

    $this->artisan('inpost:install', ['--shipping-id' => (string) $locker->id])
        ->expectsOutputToContain("[already done] shippings row {$locker->id} already uses")
        ->expectsOutputToContain('[already done] 2 operating InPost points are stored.')
        ->assertSuccessful();

    $this->artisan('inpost:install')
        ->expectsOutputToContain("[already done] shippings row(s) {$locker->id} already use")
        ->assertSuccessful();

    Http::assertSentCount(1);
});

it('writes nothing on a dry run with --shipping-id', function (): void {
    $locker = Shipping::factory()->withName('Paczkomat')->create();

    $this->artisan('inpost:install', ['--shipping-id' => (string) $locker->id, '--dry-run' => true])
        ->expectsOutputToContain("[would] Bind shippings row {$locker->id}")
        ->assertSuccessful();

    expect(inPostInstallHandlers())->toBe([$locker->id => null]);
    Http::assertNothingSent();
});

it('refuses an unknown row and a row bound to another handler', function (): void {
    $other = Shipping::factory()->withName('Paczkomat')->create(['handler' => 'apaczka_dpd']);

    $this->artisan('inpost:install', ['--shipping-id' => '999999'])->expectsOutputToContain('does not exist')->assertFailed();
    $this->artisan('inpost:install', ['--shipping-id' => (string) $other->id])->expectsOutputToContain("'apaczka_dpd' handler")->assertFailed();

    expect(inPostInstallHandlers())->toBe([$other->id => 'apaczka_dpd']);
    Http::assertNothingSent();
});

it('rejects --shipping-id together with --create, and a malformed id', function (array $options): void {
    $this->artisan('inpost:install', $options)->assertExitCode(2);

    expect(DB::table('shippings')->count())->toBe(0);
})->with([
    'both' => [['--shipping-id' => '1', '--create' => true]],
    'not a number' => [['--shipping-id' => 'abc']],
    'zero' => [['--shipping-id' => '0']],
]);

it('creates one inactive row named in every translation locale, and only once', function (): void {
    InPostPointsApi::fake([1 => InPostPointsApi::page(['KRA01M'])]);

    $this->artisan('inpost:install', ['--create' => true])->expectsOutputToContain('[done] Created shippings row')->assertSuccessful();
    $this->artisan('inpost:install', ['--create' => true])->expectsOutputToContain('[already done]')->assertSuccessful();

    $created = Shipping::query()->where('handler', 'inpost_locker')->sole();

    expect($created->active)->toBeFalse()
        ->and($created->price)->toBe(0)
        ->and(DB::table('shipping_translations')->where('shipping_id', $created->id)->orderBy('locale')->pluck('locale')->all())
        ->toBe(collect(config('translatable.locales'))->sort()->values()->all())
        ->and(DB::table('shipping_translations')->where('shipping_id', $created->id)->pluck('name')->unique()->all())->toBe(['Paczkomat InPost']);
});

it('writes nothing on a dry run with --create', function (): void {
    $this->artisan('inpost:install', ['--create' => true, '--dry-run' => true])->expectsOutputToContain('[would] Create')->assertSuccessful();

    expect(DB::table('shippings')->count())->toBe(0);
});

it('leaves the row unbound when the first sync fails, and can be run again', function (): void {
    $locker = Shipping::factory()->withName('Paczkomat')->create();
    $answer = 500;
    Http::fake(static function () use (&$answer) {
        return is_int($answer) ? Http::response('error', $answer) : Http::response($answer);
    });

    $this->artisan('inpost:install', ['--shipping-id' => (string) $locker->id])
        ->expectsOutputToContain('The first points sync failed')
        ->expectsOutputToContain('left unbound')
        ->assertFailed();

    expect(inPostInstallHandlers())->toBe([$locker->id => null])
        ->and(PaczkomatPoint::query()->count())->toBe(0);

    $answer = InPostPointsApi::page(['KRA01M']);

    $this->artisan('inpost:install', ['--shipping-id' => (string) $locker->id])->assertSuccessful();

    expect(inPostInstallHandlers())->toBe([$locker->id => 'inpost_locker']);
});

it('creates no row when the first sync fails', function (): void {
    InPostPointsApi::fake([1 => 500]);

    $this->artisan('inpost:install', ['--create' => true])->assertFailed();

    expect(DB::table('shippings')->count())->toBe(0);
});

it('warns and needs --force to bind a second row while another one uses the handler', function (): void {
    $bound = Shipping::factory()->withName('Paczkomat')->withHandler('inpost_locker')->create();
    $second = Shipping::factory()->withName('Paczkomat 2')->create();
    InPostPointsApi::fake([1 => InPostPointsApi::page(['KRA01M'])]);

    $this->artisan('inpost:install', ['--shipping-id' => (string) $second->id])
        ->expectsOutputToContain('--force')
        ->assertFailed();

    expect(inPostInstallHandlers())->toBe([$bound->id => 'inpost_locker', $second->id => null]);
    Http::assertNothingSent();

    $this->artisan('inpost:install', ['--shipping-id' => (string) $second->id, '--force' => true])->assertSuccessful();

    expect(inPostInstallHandlers())->toBe([$bound->id => 'inpost_locker', $second->id => 'inpost_locker']);
});

it('creates nothing with --create when a row is already bound, says so and exits 0', function (): void {
    $bound = Shipping::factory()->withName('Paczkomat')->withHandler('inpost_locker')->create();
    InPostPointsApi::fake([1 => InPostPointsApi::page(['KRA01M'])]);

    $this->artisan('inpost:install', ['--create' => true])
        ->expectsOutputToContain("shippings row(s) {$bound->id} already use")
        ->expectsOutputToContain('Nothing was created')
        ->assertSuccessful();

    expect(DB::table('shippings')->count())->toBe(1);
});

it('stops before anything else when the migrations have not run', function (): void {
    $locker = Shipping::factory()->withName('Paczkomat')->create();
    Schema::table('paczkomat_points', static function ($table): void {
        $table->dropColumn('city');
    });

    $this->artisan('inpost:install', ['--shipping-id' => (string) $locker->id])
        ->expectsOutputToContain('php artisan migrate --pretend')
        ->assertFailed();

    expect(inPostInstallHandlers())->toBe([$locker->id => null]);
});
