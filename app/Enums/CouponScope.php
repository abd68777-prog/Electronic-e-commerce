<?php

namespace App\Enums;

enum CouponScope: string
{
    case All = 'all';
    case Category = 'category';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
