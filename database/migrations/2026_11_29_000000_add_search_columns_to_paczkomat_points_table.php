<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Plain city, postcode and street columns, so the locker picker searches with portable LIKE
 * instead of MySQL JSON functions. inpost:sync-points fills them from address_details; this
 * migration backfills existing rows the same way (PHP json_decode, no JSON SQL), so search
 * works right after deploy instead of after the next nightly sync.
 *
 * No indexes on purpose: the picker matches city and street with a contains LIKE, which cannot
 * use a B-tree index, so an index would only cost writes during the nightly sync.
 *
 * Guarded with Schema::hasColumn so a re-run, or a shop that already has the columns, is safe.
 */
return new class extends Migration
{
    private const array COLUMNS = ['city', 'postcode', 'street'];

    private const int BACKFILL_CHUNK = 1000;

    public function up(): void
    {
        Schema::table('paczkomat_points', function (Blueprint $table): void {
            foreach (self::COLUMNS as $column) {
                if (!Schema::hasColumn('paczkomat_points', $column)) {
                    $table->string($column)->nullable();
                }
            }
        });

        DB::table('paczkomat_points')
            ->whereNull('city')
            ->whereNotNull('address_details')
            ->select(['id', 'address_details'])
            ->chunkById(self::BACKFILL_CHUNK, function ($rows): void {
                DB::transaction(function () use ($rows): void {
                    foreach ($rows as $row) {
                        $details = is_string($row->address_details) ? json_decode($row->address_details, true) : null;

                        if (!is_array($details)) {
                            continue;
                        }

                        DB::table('paczkomat_points')->where('id', $row->id)->update([
                            'city' => $this->part($details, 'city'),
                            'postcode' => $this->part($details, 'post_code'),
                            'street' => $this->street($details),
                        ]);
                    }
                });
            });
    }

    public function down(): void
    {
        Schema::table('paczkomat_points', function (Blueprint $table): void {
            foreach (self::COLUMNS as $column) {
                if (Schema::hasColumn('paczkomat_points', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }

    /**
     * @param  array<mixed>  $details
     */
    private function part(array $details, string $key): ?string
    {
        $value = $details[$key] ?? null;

        if (!is_string($value) && !is_int($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, 255);
    }

    /**
     * Street and building number, e.g. "Wadowicka 4", so "Wadowicka 4" finds the point.
     *
     * @param  array<mixed>  $details
     */
    private function street(array $details): ?string
    {
        $street = trim(($this->part($details, 'street') ?? '').' '.($this->part($details, 'building_number') ?? ''));

        return $street === '' ? null : mb_substr($street, 0, 255);
    }
};
