<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Reads ?per_page= with the defaults and caps from docs/openapi.yaml
 * (StorePerPage: default 24, max 48; AdminPerPage: default 25, max 25).
 */
final class PerPage
{
    public const STORE_DEFAULT = 24;

    public const STORE_MAX = 48;

    public const ADMIN_DEFAULT = 25;

    public const ADMIN_MAX = 25;

    /** The audit log alone loads 50 at a time (REQ13). */
    public const AUDIT_MAX = 50;

    public static function store(?Request $request = null): int
    {
        return self::resolve($request ?? request(), self::STORE_MAX, self::STORE_DEFAULT);
    }

    public static function admin(?Request $request = null): int
    {
        return self::resolve($request ?? request(), self::ADMIN_MAX, self::ADMIN_DEFAULT);
    }

    public static function resolve(Request $request, int $max, int $default): int
    {
        $value = filter_var($request->query('per_page'), FILTER_VALIDATE_INT);

        if ($value === false || $value < 1) {
            return min($default, $max);
        }

        return min($value, $max);
    }
}
