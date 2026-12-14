<?php

namespace App\Enums;

enum CartLineStatus: string
{
    case Ok = 'ok';
    case PriceChanged = 'price_changed';
    case Unavailable = 'unavailable';
    case Removed = 'removed';

    /** The line asks for more than the variant has left (REQ12). The store never sees the stock itself. */
    case NotEnoughStock = 'not_enough_stock';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
