<?php

declare(strict_types=1);

namespace Core45\InPost\Points;

/**
 * Reads the InPost address_details shape {city, post_code, street, building_number, ...}.
 * Every reader tolerates a value that is not an array, because the API is not trusted.
 */
final class PointAddress
{
    private const int MAX_LENGTH = 255;

    /**
     * The plain search columns of paczkomat_points. street is the street and building number,
     * e.g. "Wadowicka 4", so a customer typing the address finds the point.
     *
     * @return array{city: string|null, postcode: string|null, street: string|null}
     */
    public static function searchColumns(mixed $details): array
    {
        $details = is_array($details) ? $details : [];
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
     * @param  mixed  $details  an address array; anything else reads as empty
     */
    public static function part(mixed $details, string $key): string
    {
        $value = is_array($details) ? ($details[$key] ?? null) : null;

        return is_string($value) || is_int($value) ? trim((string) $value) : '';
    }

    private static function nullable(string $value): ?string
    {
        $value = mb_scrub($value);

        return $value === '' ? null : mb_substr($value, 0, self::MAX_LENGTH);
    }
}
