<?php

namespace App\Enums;

enum PageKey: string
{
    case About = 'about';
    case Contact = 'contact';
    case Warranty = 'warranty';
    case Terms = 'terms';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
