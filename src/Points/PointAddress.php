<?php

declare(strict_types=1);

namespace Core45\InPost\Points;

/**
 * Reads the InPost address_details shape {city, post_code, street, building_number, ...}.
 */
final class PointAddress
{
    private const int MAX_LENGTH = 255;

    /**
     * The plain search columns of paczkomat_points. street is the street and building number,
     * e.g. "Wadowicka 4", so a customer typing the address finds the point.
     *
     * @param  array<mixed>  $details
     * @return array{city: string|null, postcode: string|null, street: string|null}
     */
    public static function searchColumns(array $details): array
    {
        $street = trim(self::part($details, 'street').' '.self::part($details, 'building_number'));

        return [
            'city' => self::nullable(self::part($details, 'city')),
            'postcode' => self::nullable(self::part($details, 'post_code')),
            'street' => self::nullable($street),
        ];
    }

    /**
     * A trimmed string value of the address, '' when missing or not a string or integer.
     *
     * @param  array<mixed>  $details
     */
    public static function part(array $details, string $key): string
    {
        $value = $details[$key] ?? null;

        return is_string($value) || is_int($value) ? trim((string) $value) : '';
    }

    private static function nullable(string $value): ?string
    {
        return $value === '' ? null : mb_substr($value, 0, self::MAX_LENGTH);
    }
}
