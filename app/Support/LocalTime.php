<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Dates entered in the panel: an ISO string with its zone, or without one in Damascus time.
 */
final class LocalTime
{
    public static function toUtc(?string $value): ?Carbon
    {
        return blank($value) ? null : Carbon::parse($value, 'Asia/Damascus')->utc();
    }
}
