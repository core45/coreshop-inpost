<?php

declare(strict_types=1);

namespace Core45\InPost\Enums;

/**
 * InPost locker parcel sizes (gabaryty A, B, C). Dimensions are the largest parcel each
 * locker compartment takes, in millimetres, smallest first; every size carries up to 25 kg.
 */
enum ParcelTemplate: string
{
    case Small = 'small';
    case Medium = 'medium';
    case Large = 'large';

    /** Heaviest parcel a locker takes, in grams. */
    public const int MAX_WEIGHT_GRAMS = 25000;

    public function label(): string
    {
        return __('inpost::shipx.parcel_template.'.$this->value);
    }

    /**
     * @return array{int, int, int} height, width, length in mm, ascending
     */
    public function dimensions(): array
    {
        return match ($this) {
            self::Small => [80, 380, 640],
            self::Medium => [190, 380, 640],
            self::Large => [380, 410, 640],
        };
    }

    public function volume(): int
    {
        [$a, $b, $c] = $this->dimensions();

        return $a * $b * $c;
    }

    /**
     * @return array<string, string> value => translated label
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
