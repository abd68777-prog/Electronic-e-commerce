<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Reads ?per_page= (default 20) with a cap: 48 for the store, 25 for the admin panel.
 */
final class PerPage
{
    public const DEFAULT = 20;

    public const STORE_MAX = 48;

    public const ADMIN_MAX = 25;

    public static function store(?Request $request = null): int
    {
        return self::resolve($request ?? request(), self::STORE_MAX);
    }

    public static function admin(?Request $request = null): int
    {
        return self::resolve($request ?? request(), self::ADMIN_MAX);
    }

    public static function resolve(Request $request, int $max): int
    {
        $value = filter_var($request->query('per_page'), FILTER_VALIDATE_INT);

        if ($value === false || $value < 1) {
            return min(self::DEFAULT, $max);
        }

        return min($value, $max);
    }
}
