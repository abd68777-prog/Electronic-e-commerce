<?php

namespace App\Enums;

enum OrderType: string
{
    case Retail = 'retail';
    case Wholesale = 'wholesale';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
