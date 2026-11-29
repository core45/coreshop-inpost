<?php

declare(strict_types=1);

namespace Core45\InPost\Enums;

/**
 * Label size: normal (A4 sheet) or A6 (label printers).
 */
enum LabelType: string
{
    case Normal = 'normal';
    case A6 = 'A6';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return ['normal' => __('inpost::shipx.label_type.normal'), 'A6' => 'A6'];
    }
}
