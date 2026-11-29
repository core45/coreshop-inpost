<?php

declare(strict_types=1);

namespace Core45\InPost\Enums;

/**
 * Label file format, as ShipX spells it in the format parameter.
 */
enum LabelFormat: string
{
    case Pdf = 'Pdf';
    case Zpl = 'Zpl';
    case Epl = 'Epl';

    public function mimeType(): string
    {
        return $this === self::Pdf ? 'application/pdf' : 'text/plain';
    }

    public function extension(): string
    {
        return strtolower($this->value);
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return ['Pdf' => 'PDF', 'Zpl' => 'ZPL', 'Epl' => 'EPL'];
    }
}
