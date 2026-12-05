<?php

namespace App\Enums;

enum CouponUsageStatus: string
{
    case Active = 'active';
    case Returned = 'returned';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
