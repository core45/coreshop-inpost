<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function inPostSearchColumnsMigration(): Migration
{
    return require base_path('packages/coreshop-inpost/database/migrations/2026_11_29_000000_add_search_columns_to_paczkomat_points_table.php');
}

it('adds the search columns and backfills them from address_details', function (): void {
    $migration = inPostSearchColumnsMigration();
    $migration->down();

    expect(Schema::hasColumn('paczkomat_points', 'city'))->toBeFalse();

    DB::table('paczkomat_points')->insert([
        ['href' => '', 'name' => 'KRA01M', 'status' => 'Operating', 'address_details' => json_encode(['city' => 'Kraków', 'post_code' => '30-415', 'street' => 'Wadowicka', 'building_number' => '4'])],
        ['href' => '', 'name' => 'NOA01M', 'status' => 'Operating', 'address_details' => null],
    ]);

    $migration->up();

    expect((array) DB::table('paczkomat_points')->where('name', 'KRA01M')->first(['city', 'postcode', 'street']))
        ->toBe(['city' => 'Kraków', 'postcode' => '30-415', 'street' => 'Wadowicka 4'])
        ->and(DB::table('paczkomat_points')->where('name', 'NOA01M')->value('city'))->toBeNull();
});

it('adds missing_since once and removes it on rollback', function (): void {
    $migration = require base_path('packages/coreshop-inpost/database/migrations/2026_11_29_000100_add_missing_since_to_paczkomat_points_table.php');

    expect(Schema::hasColumn('paczkomat_points', 'missing_since'))->toBeTrue();

    $migration->up();
    $migration->down();

    expect(Schema::hasColumn('paczkomat_points', 'missing_since'))->toBeFalse();

    $migration->up();

    expect(Schema::hasColumn('paczkomat_points', 'missing_since'))->toBeTrue();
});

it('creates no indexes on the search columns, since a contains search cannot use them', function (): void {
    $indexed = collect(Schema::getIndexes('paczkomat_points'))->pluck('columns')->flatten()->all();

    expect($indexed)->not->toContain('city')->not->toContain('postcode')->not->toContain('street');
});

it('is safe to run again when the columns already exist', function (): void {
    inPostSearchColumnsMigration()->up();

    expect(Schema::hasColumns('paczkomat_points', ['city', 'postcode', 'street']))->toBeTrue();
});
