<?php

declare(strict_types=1);

namespace Core45\InPost\Database\Factories;

use Core45\InPost\Models\PaczkomatPoint;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Rows in the real InPost points API shape: address {line1, line2} and address_details
 * {city, post_code, street, building_number, ...}, plus the plain search columns the sync fills.
 *
 * @extends Factory<PaczkomatPoint>
 */
class PaczkomatPointFactory extends Factory
{
    protected $model = PaczkomatPoint::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $street = fake()->streetName();
        $buildingNumber = (string) fake()->buildingNumber();
        $city = fake()->city();
        $postCode = fake()->numerify('##-###');

        return [
            'href' => fake()->url(),
            'name' => strtoupper(fake()->lexify('???')).fake()->numerify('###').'M',
            'type' => ['parcel_locker'],
            'status' => PaczkomatPoint::STATUS_OPERATING,
            'location' => [
                'latitude' => fake()->randomFloat(6, 49.0, 54.5),
                'longitude' => fake()->randomFloat(6, 14.0, 24.0),
            ],
            'location_type' => 'outdoor',
            'location_description' => fake()->sentence(),
            'location_description_1' => null,
            'location_description_2' => null,
            'opening_hours' => '24/7',
            'address' => [
                'line1' => $street.' '.$buildingNumber,
                'line2' => $postCode.' '.$city,
            ],
            'address_details' => [
                'city' => $city,
                'province' => fake()->word(),
                'post_code' => $postCode,
                'street' => $street,
                'building_number' => $buildingNumber,
                'flat_number' => null,
            ],
            'phone_number' => null,
            'payment_point_descr' => null,
            'functions' => ['parcel_collect', 'parcel_send'],
            'agency' => null,
            'image_url' => null,
            'city' => $city,
            'postcode' => $postCode,
            'street' => $street.' '.$buildingNumber,
        ];
    }

    public function operating(): static
    {
        return $this->state(['status' => PaczkomatPoint::STATUS_OPERATING]);
    }

    public function nonOperating(): static
    {
        return $this->state(['status' => PaczkomatPoint::STATUS_NON_OPERATING]);
    }
}
