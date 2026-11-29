<?php

declare(strict_types=1);

namespace Core45\InPost\Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Fakes the InPost points API (GET ?page=N&per_page=M) for the coreshop-inpost tests.
 */
final class InPostPointsApi
{
    /**
     * One API item in the real points API shape.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function item(string $name, array $overrides = []): array
    {
        return array_replace([
            'href' => 'https://api-pl-points.easypack24.net/v1/points/'.$name,
            'name' => $name,
            'type' => ['parcel_locker'],
            'status' => 'Operating',
            'location' => ['latitude' => 50.06, 'longitude' => 19.94],
            'location_type' => 'Outdoor',
            'location_description' => 'Przy sklepie',
            'location_description_1' => null,
            'location_description_2' => null,
            'opening_hours' => '24/7',
            'address' => ['line1' => 'Wadowicka 4', 'line2' => '30-415 Kraków'],
            'address_details' => [
                'city' => 'Kraków',
                'province' => 'małopolskie',
                'post_code' => '30-415',
                'street' => 'Wadowicka',
                'building_number' => '4',
                'flat_number' => null,
            ],
            'phone_number' => null,
            'payment_point_descr' => null,
            'functions' => ['parcel_collect', 'parcel_send'],
            'agency' => null,
            'image_url' => null,
        ], $overrides);
    }

    /**
     * @param  list<string|array<string, mixed>>  $items  names, or full items
     * @return array{total_pages: int, items: list<array<string, mixed>>}
     */
    public static function page(array $items, int $totalPages = 1): array
    {
        return [
            'total_pages' => $totalPages,
            'items' => array_map(static fn (string|array $item): array => is_string($item) ? self::item($item) : $item, $items),
        ];
    }

    /**
     * Answers each page number with a body (array) or an HTTP status (int); a missing page is a 404.
     *
     * @param  array<int, array<string, mixed>|int|string>  $pages
     */
    public static function fake(array $pages): void
    {
        Http::fake(static function (Request $request) use ($pages) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $answer = $pages[(int) ($query['page'] ?? 0)] ?? 404;

            if ($answer === 'connection') {
                throw new ConnectionException('Connection timed out');
            }

            return is_int($answer) ? Http::response('error', $answer) : Http::response($answer);
        });
    }
}
