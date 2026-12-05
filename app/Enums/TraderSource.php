<?php

namespace App\Enums;

enum TraderSource: string
{
    case Signup = 'signup';
    case Upgrade = 'upgrade';
    case Manual = 'manual';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
