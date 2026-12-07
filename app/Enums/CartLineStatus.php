<?php

namespace App\Enums;

enum CartLineStatus: string
{
    case Ok = 'ok';
    case PriceChanged = 'price_changed';
    case Unavailable = 'unavailable';
    case Removed = 'removed';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
