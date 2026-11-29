<?php

declare(strict_types=1);

use Core45\InPost\Livewire\InPostLockerPicker;
use Core45\InPost\Models\PaczkomatPoint;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

beforeEach(function (): void {
    PaczkomatPoint::factory()->create(['name' => 'KRA01M', 'city' => 'Kraków', 'postcode' => '30-415', 'street' => 'Wadowicka 4']);
    PaczkomatPoint::factory()->create(['name' => 'WAW01M', 'city' => 'Warszawa', 'postcode' => '00-001', 'street' => 'Marszałkowska 10']);
    PaczkomatPoint::factory()->nonOperating()->create(['name' => 'KRA99M', 'city' => 'Kraków', 'postcode' => '30-999', 'street' => 'Zamknięta 1']);
});

it('finds operating points by code, city, postcode or street', function (string $search): void {
    Livewire::test('inpost-locker-picker')
        ->set('search', $search)
        ->assertSee('KRA01M')
        ->assertDontSee('WAW01M')
        ->assertDontSee('KRA99M');
})->with(['code' => ['kra01'], 'city' => ['Kraków'], 'postcode' => ['30-415'], 'street' => ['Wadowicka 4']]);

it('does not search with a single character, and shows the not-found message instead', function (): void {
    Livewire::test(InPostLockerPicker::class)
        ->set('search', 'K')
        ->assertDontSee('KRA01M')
        ->assertSee(__('inpost::messages.picker.not_found'));
});

it('matches the code and postcode as a prefix, city and street anywhere', function (string $search, bool $found): void {
    $component = Livewire::test(InPostLockerPicker::class)->set('search', $search);

    $found ? $component->assertSee('KRA01M') : $component->assertDontSee('KRA01M');
})->with([
    'code prefix' => ['KRA', true],
    'code middle' => ['A01M', false],
    'postcode prefix' => ['30-4', true],
    'postcode middle' => ['0-415', false],
    'city middle' => ['rak', true],
    'street middle' => ['dowic', true],
]);

it('renders a point whose stored address is a scalar', function (): void {
    DB::table('paczkomat_points')->insert(['href' => '', 'name' => 'BAD01M', 'status' => 'Operating', 'address' => '"abc"', 'address_details' => '"xyz"', 'city' => 'Gdynia', 'created_at' => now(), 'updated_at' => now()]);

    Livewire::test(InPostLockerPicker::class)
        ->set('search', 'Gdynia')
        ->assertSee('BAD01M');

    expect(PaczkomatPoint::query()->where('name', 'BAD01M')->firstOrFail()->addressLines())->toBe([]);
});

it('matches an underscore typed by the customer literally, not as a one-character wildcard', function (): void {
    PaczkomatPoint::factory()->create(['name' => 'UND01M', 'street' => 'A_B 1']);
    PaczkomatPoint::factory()->create(['name' => 'ANY01M', 'street' => 'AxB 1']);

    Livewire::test(InPostLockerPicker::class)
        ->set('search', 'A_B')
        ->assertSee('UND01M')
        ->assertDontSee('ANY01M');
});

it('matches a percent sign typed by the customer literally', function (): void {
    PaczkomatPoint::factory()->create(['name' => 'PCT01M', 'street' => '100% Plaza 1']);

    Livewire::test(InPostLockerPicker::class)
        ->set('search', '0% P')
        ->assertSee('PCT01M')
        ->assertDontSee('KRA01M');
});

it('treats LIKE wildcards typed by the customer as plain characters', function (string $search): void {
    Livewire::test(InPostLockerPicker::class)
        ->set('search', $search)
        ->assertDontSee('KRA01M')
        ->assertDontSee('WAW01M')
        ->assertSee(__('inpost::messages.picker.not_found'));
})->with(['percent' => ['%'], 'underscore' => ['_'], 'escape character' => ['!']]);

it('dispatches the shipping-core event with handler and code when an operating point is chosen', function (): void {
    Livewire::test(InPostLockerPicker::class)
        ->call('selectDeliveryPoint', 'KRA01M')
        ->assertSet('selectedCode', 'KRA01M')
        ->assertSet('showDropdown', false)
        ->assertDispatched('delivery-point-selected', handler: 'inpost_locker', code: 'KRA01M');
});

it('selects nothing for a non-operating, unknown or malformed code', function (mixed $code): void {
    Livewire::test(InPostLockerPicker::class)
        ->call('selectDeliveryPoint', $code)
        ->assertSet('selectedCode', null)
        ->assertNotDispatched('delivery-point-selected');
})->with(['non-operating' => ['KRA99M'], 'unknown' => ['NOPE01M'], 'blank' => [' '], 'array' => [['KRA01M']], 'null' => [null]]);

it('clears the selection and tells the host', function (): void {
    Livewire::test(InPostLockerPicker::class)
        ->call('selectDeliveryPoint', 'KRA01M')
        ->call('clearSelection')
        ->assertSet('selectedCode', null)
        ->assertSet('search', '')
        ->assertDispatched('delivery-point-clear');
});

it('shows ten points at a time and loads more on request', function (): void {
    PaczkomatPoint::factory()->count(12)->sequence(fn ($sequence): array => ['name' => sprintf('GDA%02dM', $sequence->index)])->create();

    Livewire::test(InPostLockerPicker::class)
        ->set('search', 'GDA')
        ->assertViewHas('deliveryPoints', fn ($points): bool => $points->count() === 10)
        ->assertViewHas('hasMoreResults', true)
        ->call('loadMore')
        ->assertViewHas('deliveryPoints', fn ($points): bool => $points->count() === 12)
        ->assertViewHas('hasMoreResults', false);
});

it('does not let a request set the page counter directly', function (): void {
    Livewire::test(InPostLockerPicker::class)->set('currentPage', 999);
})->throws(CannotUpdateLockedPropertyException::class);
