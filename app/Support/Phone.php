<?php

namespace App\Support;

/**
 * Phone numbers are stored in international form (+963…). Local Syrian input is accepted:
 * "0944 123 456" and "944123456" become "+963944123456", "00963…" becomes "+963…".
 */
final class Phone
{
    public const DEFAULT_COUNTRY_CODE = '963';

    /** A plus sign followed by 7 to 15 digits (E.164). */
    public const PATTERN = '/^\+[1-9]\d{6,14}$/';

    public static function normalize(string $phone): string
    {
        $phone = preg_replace('/[\s\-().]/', '', trim($phone)) ?? '';

        if ($phone === '' || str_starts_with($phone, '+')) {
            return $phone;
        }

        if (str_starts_with($phone, '00')) {
            return '+'.substr($phone, 2);
        }

        if (str_starts_with($phone, '0')) {
            return '+'.self::DEFAULT_COUNTRY_CODE.substr($phone, 1);
        }

        if (str_starts_with($phone, self::DEFAULT_COUNTRY_CODE) && strlen($phone) > 10) {
            return '+'.$phone;
        }

        return '+'.self::DEFAULT_COUNTRY_CODE.$phone;
    }
}
