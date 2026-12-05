<?php

namespace App\Enums;

enum BannerLinkType: string
{
    case Product = 'product';
    case Category = 'category';
    case Brand = 'brand';
    case Url = 'url';
    case None = 'none';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
