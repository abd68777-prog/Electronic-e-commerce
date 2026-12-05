<?php

namespace App\Enums;

enum UserType: string
{
    case Staff = 'staff';
    case Owner = 'owner';
    case Trader = 'trader';
    case Customer = 'customer';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
