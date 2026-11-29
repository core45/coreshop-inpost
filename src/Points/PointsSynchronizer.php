<?php

declare(strict_types=1);

namespace Core45\InPost\Points;

use Carbon\CarbonImmutable;
use Core45\InPost\Models\PaczkomatPoint;
use Illuminate\Support\Facades\DB;
use JsonException;

/**
 * Writes a complete points list into paczkomat_points in one transaction.
 *
 * Upserts by the unique `name`, so row ids stay stable, and never deletes or truncates. A
 * stored point missing from the list is deactivated only on its second consecutive miss: the
 * first miss sets `missing_since`, the second sets PaczkomatPoint::STATUS_NON_OPERATING. A
 * point listed again gets `missing_since` null and its API status back. Names are compared
 * case-insensitively, like the database unique index. Every written row gets the same
 * updated_at, so MAX(updated_at) is the time of the last successful sync (lastSyncedAt()).
 */
final class PointsSynchronizer
{
    private const int CHUNK = 500;

    /** Length of a varchar(255) column. */
    public const int MAX_NAME_LENGTH = 255;

    private const int MAX_TEXT_LENGTH = 60000;

    /** @var list<string> */
    private const array JSON_COLUMNS = ['type', 'location', 'address', 'address_details', 'functions'];

    /** @var list<string> Columns of type string (varchar 255); the others are text. */
    private const array STRING_COLUMNS = ['href', 'status', 'location_type'];

    /** @var list<string> API fields copied as-is (JSON-encoded where listed above). */
    private const array API_COLUMNS = [
        'href', 'type', 'status', 'location', 'location_type', 'location_description',
        'location_description_1', 'location_description_2', 'opening_hours', 'address',
        'address_details', 'phone_number', 'payment_point_descr', 'functions', 'agency', 'image_url',
    ];

    /** @var list<string> */
    private const array SEARCH_COLUMNS = ['city', 'postcode', 'street'];

    /**
     * Consumes $points: rows are built and written one chunk at a time and the written items
     * are dropped, so no second full copy of a 40 000-item list exists.
     *
     * @param  array<string, array<string, mixed>>  $points  API items keyed by point name, from a complete fetch
     * @return array{created: int, updated: int, deactivated: int, missing: int, skipped: int}
     */
    public function apply(array &$points): array
    {
        $now = CarbonImmutable::now();
        $fetchedCount = count($points);

        return DB::transaction(function () use (&$points, $now, $fetchedCount): array {
            $table = (new PaczkomatPoint)->getTable();
            $fetchedKeys = [];

            foreach (array_keys($points) as $name) {
                $fetchedKeys[mb_strtolower((string) $name)] = true;
            }

            [$matched, $firstMiss, $secondMiss] = $this->classifyStored($table, $fetchedKeys);

            $skipped = 0;

            while ($points !== []) {
                $rows = [];

                foreach (array_splice($points, 0, self::CHUNK) as $name => $point) {
                    $row = $this->row((string) $name, $point, $now);

                    if ($row === null) {
                        $skipped++;

                        continue;
                    }

                    $rows[] = $row;
                }

                if ($rows !== []) {
                    DB::table($table)->upsert($rows, ['name'], [...self::API_COLUMNS, ...self::SEARCH_COLUMNS, 'missing_since', 'updated_at']);
                }
            }

            foreach (array_chunk($firstMiss, self::CHUNK) as $chunk) {
                DB::table($table)->whereIn('name', $chunk)->update(['missing_since' => $now, 'updated_at' => $now]);
            }

            foreach (array_chunk($secondMiss, self::CHUNK) as $chunk) {
                DB::table($table)->whereIn('name', $chunk)->update([
                    'status' => PaczkomatPoint::STATUS_NON_OPERATING,
                    'updated_at' => $now,
                ]);
            }

            $created = max(0, $fetchedCount - $skipped - $matched);

            return [
                'created' => $created,
                'updated' => max(0, $fetchedCount - $skipped - $created),
                'deactivated' => count($secondMiss),
                'missing' => count($firstMiss),
                'skipped' => $skipped,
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
     * Reads the stored names once: how many are in the fetched list, which operating points are
     * missing for the first time, and which are missing for the second consecutive time.
     *
     * @param  array<string, true>  $fetchedKeys  lower-cased fetched names
     * @return array{int, list<string>, list<string>} [matched, first misses, second misses]
     */
    private function classifyStored(string $table, array $fetchedKeys): array
    {
        $matched = 0;
        $firstMiss = [];
        $secondMiss = [];

        foreach (DB::table($table)->select(['name', 'status', 'missing_since'])->cursor() as $stored) {
            $name = (string) $stored->name;

            if (isset($fetchedKeys[mb_strtolower($name)])) {
                $matched++;

                continue;
            }

            if ($stored->status === PaczkomatPoint::STATUS_NON_OPERATING) {
                continue;
            }

            if ($stored->missing_since === null) {
                $firstMiss[] = $name;
            } else {
                $secondMiss[] = $name;
            }
        }

        return [$matched, $firstMiss, $secondMiss];
    }

    /**
     * One upsert row, or null for a point whose name cannot be stored (too long or invalid UTF-8).
     * Values are cut to their column length and scrubbed of invalid UTF-8, and JSON columns hold
     * only arrays, so one malformed value cannot abort the whole sync.
     *
     * @param  array<string, mixed>  $point
     * @return array<string, mixed>|null
     */
    private function row(string $name, array $point, CarbonImmutable $now): ?array
    {
        if ($name === '' || mb_strlen($name) > self::MAX_NAME_LENGTH || !mb_check_encoding($name, 'UTF-8')) {
            return null;
        }

        $row = ['name' => $name, 'missing_since' => null, 'created_at' => $now, 'updated_at' => $now];

        foreach (self::API_COLUMNS as $column) {
            $value = $point[$column] ?? null;
            $row[$column] = in_array($column, self::JSON_COLUMNS, true)
                ? $this->json($value)
                : $this->text($value, in_array($column, self::STRING_COLUMNS, true) ? self::MAX_NAME_LENGTH : self::MAX_TEXT_LENGTH);
        }

        $row['href'] ??= '';
        $row['status'] ??= '';

        return [...$row, ...PointAddress::searchColumns($point['address_details'] ?? null)];
    }

    private function json(mixed $value): ?string
    {
        if (!is_array($value)) {
            return null;
        }

        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (JsonException) {
            return null;
        }
    }

    private function text(mixed $value, int $maxLength): ?string
    {
        return is_scalar($value) ? mb_substr(mb_scrub((string) $value), 0, $maxLength) : null;
    }
}
