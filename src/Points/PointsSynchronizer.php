<?php

declare(strict_types=1);

namespace Core45\InPost\Points;

use Carbon\CarbonImmutable;
use Core45\InPost\Models\PaczkomatPoint;
use Illuminate\Support\Facades\DB;

/**
 * Writes a complete points list into paczkomat_points in one transaction.
 *
 * Upserts by the unique `name`, so row ids stay stable, and never deletes or truncates: a
 * stored point missing from the list gets PaczkomatPoint::STATUS_NON_OPERATING. Every
 * written row gets the same updated_at, so MAX(updated_at) is the time of the last successful
 * sync (lastSyncedAt()); no extra table or cache key is needed, and a cache:clear cannot make
 * shipping:doctor report a fresh table as stale.
 */
final class PointsSynchronizer
{
    private const int CHUNK = 500;

    /** @var list<string> */
    private const array JSON_COLUMNS = ['type', 'location', 'address', 'address_details', 'functions'];

    /** @var list<string> API fields copied as-is (JSON-encoded where listed above). */
    private const array API_COLUMNS = [
        'href', 'type', 'status', 'location', 'location_type', 'location_description',
        'location_description_1', 'location_description_2', 'opening_hours', 'address',
        'address_details', 'phone_number', 'payment_point_descr', 'functions', 'agency', 'image_url',
    ];

    /** @var list<string> */
    private const array SEARCH_COLUMNS = ['city', 'postcode', 'street'];

    /**
     * @param  array<string, array<string, mixed>>  $points  API items keyed by point name, from a complete fetch
     * @return array{created: int, updated: int, deactivated: int}
     */
    public function apply(array $points): array
    {
        $now = CarbonImmutable::now();
        $rows = [];

        foreach ($points as $name => $point) {
            $rows[] = $this->row((string) $name, $point, $now);
        }

        return DB::transaction(function () use ($rows, $points, $now): array {
            $table = (new PaczkomatPoint)->getTable();
            $storedNames = DB::table($table)->pluck('status', 'name')->all();
            $fetchedNames = array_map(strval(...), array_keys($points));

            foreach (array_chunk($rows, self::CHUNK) as $chunk) {
                DB::table($table)->upsert($chunk, ['name'], [...self::API_COLUMNS, ...self::SEARCH_COLUMNS, 'updated_at']);
            }

            $vanished = array_keys(array_filter(
                array_diff_key($storedNames, array_flip($fetchedNames)),
                static fn (mixed $status): bool => $status !== PaczkomatPoint::STATUS_NON_OPERATING,
            ));

            foreach (array_chunk($vanished, self::CHUNK) as $chunk) {
                DB::table($table)->whereIn('name', $chunk)->update([
                    'status' => PaczkomatPoint::STATUS_NON_OPERATING,
                    'updated_at' => $now,
                ]);
            }

            $created = count(array_diff_key(array_flip($fetchedNames), $storedNames));

            return [
                'created' => $created,
                'updated' => count($fetchedNames) - $created,
                'deactivated' => count($vanished),
            ];
        });
    }

    /**
     * When the last successful sync wrote the table, or null when it is empty.
     */
    public function lastSyncedAt(): ?CarbonImmutable
    {
        $latest = PaczkomatPoint::query()->max('updated_at');

        return is_string($latest) && $latest !== '' ? CarbonImmutable::parse($latest) : null;
    }

    /**
     * @param  array<string, mixed>  $point
     * @return array<string, mixed>
     */
    private function row(string $name, array $point, CarbonImmutable $now): array
    {
        $row = ['name' => $name, 'created_at' => $now, 'updated_at' => $now];

        foreach (self::API_COLUMNS as $column) {
            $value = $point[$column] ?? null;
            $row[$column] = in_array($column, self::JSON_COLUMNS, true) && $value !== null
                ? json_encode($value, JSON_THROW_ON_ERROR)
                : (is_scalar($value) ? (string) $value : null);
        }

        $row['href'] ??= '';
        $row['status'] ??= '';

        $details = is_array($point['address_details'] ?? null) ? $point['address_details'] : [];

        return [...$row, ...PointAddress::searchColumns($details)];
    }
}
