<?php

declare(strict_types=1);

namespace Core45\InPost\Models;

use Carbon\CarbonInterface;
use Core45\InPost\Database\Factories\PaczkomatPointFactory;
use Core45\InPost\Points\PointAddress;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * An InPost point (parcel locker, POP, ...) as last fetched by inpost:sync-points.
 *
 * The InPost `name` (e.g. 'KRA01M') is the stable identity; the row id is only local. Rows
 * are never deleted: a point that vanishes from a complete fetch gets STATUS_NON_OPERATING,
 * and gets its API status back if it reappears.
 *
 * @property int $id
 * @property string $href
 * @property string $name InPost point code, e.g. 'KRA01M'
 * @property string|null $status STATUS_OPERATING when the point accepts parcels
 * @property list<string>|null $type
 * @property array<string, mixed>|null $location
 * @property string|null $location_type
 * @property string|null $location_description
 * @property array<string, mixed>|string|null $address {line1, line2}; a malformed API value may be a scalar
 * @property array<string, mixed>|null $address_details {city, province, post_code, street, building_number, flat_number}
 * @property list<string>|null $functions
 * @property CarbonInterface|null $missing_since Set when a complete sync did not list the point; a second miss deactivates it
 * @property string|null $city Search column, filled from address_details.city
 * @property string|null $postcode Search column, filled from address_details.post_code
 * @property string|null $street Search column: address_details.street and building_number
 *
 * @method static Builder<static> operating()
 */
#[UseFactory(PaczkomatPointFactory::class)]
class PaczkomatPoint extends Model
{
    /** @use HasFactory<PaczkomatPointFactory> */
    use HasFactory;

    /** The only status the API uses for a point that accepts parcels. */
    public const string STATUS_OPERATING = 'Operating';

    /**
     * Set by inpost:sync-points on a point missing from a complete fetch. Deliberately not one
     * of the API's own values (Operating, Created, Disabled seen on 2026-11-29), so a vanished
     * point stays distinguishable from one InPost switched off.
     */
    public const string STATUS_NON_OPERATING = 'NonOperating';

    protected $table = 'paczkomat_points';

    protected $fillable = [
        'href',
        'name',
        'type',
        'status',
        'location',
        'location_type',
        'location_description',
        'location_description_1',
        'location_description_2',
        'opening_hours',
        'address',
        'address_details',
        'phone_number',
        'payment_point_descr',
        'functions',
        'agency',
        'image_url',
        'missing_since',
        'city',
        'postcode',
        'street',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => 'array',
            'location' => 'array',
            'address' => 'array',
            'address_details' => 'array',
            'functions' => 'array',
            'missing_since' => 'datetime',
        ];
    }

    /**
     * The printable address lines (address.line1, address.line2), blanks dropped.
     *
     * @return list<string>
     */
    public function addressLines(): array
    {
        $address = $this->address;

        return array_values(array_filter(
            [PointAddress::part($address, 'line1'), PointAddress::part($address, 'line2')],
            static fn (string $line): bool => $line !== '',
        ));
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeOperating(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_OPERATING);
    }
}
