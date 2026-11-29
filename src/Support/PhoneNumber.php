<?php

declare(strict_types=1);

namespace Core45\InPost\Support;

/**
 * Phone number clean-up shared by the ShipX (outbound) and Returns payloads.
 */
final class PhoneNumber
{
    /**
     * Drops a "(0)" trunk prefix written after the country code ("+48 (0) 501 234 567",
     * "+44 (0)20 7946 0958"): compacted as is, it would become a different, wrong number.
     */
    public static function withoutTrunkZero(string $value): string
    {
        return trim(preg_replace('/\(\s*0\s*\)/', '', $value) ?? $value);
    }
}
