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

    /**
     * The title a page has until an admin edits it: [Arabic, English].
     *
     * @return array{0: string, 1: string}
     */
    public function defaultTitles(): array
    {
        return match ($this) {
            self::About => ['من نحن', 'About us'],
            self::Contact => ['تواصل معنا', 'Contact us'],
            self::Warranty => ['سياسة الضمان والاستبدال', 'Warranty and exchange policy'],
            self::Terms => ['الشروط والخصوصية', 'Terms and privacy'],
        };
    }
}
