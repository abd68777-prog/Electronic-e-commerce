<?php

namespace App\Enums;

enum OptionDisplay: string
{
    case Button = 'button';
    case Swatch = 'swatch';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
