<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Money helpers. Amounts are numeric strings handled with bcmath only — never float math.
 * Works on PHP 8.3 (no bcround), rounding HALF_UP away from zero by hand.
 */
final class Money
{
    private const SCALE = 2;

    /** Calculation scale for intermediate bcmath steps. */
    private const WORK_SCALE = 10;

    /**
     * Price rounding (TD 4.1), HALF_UP: an amount that rounds to 20 or more (from 19.50 up) goes to the
     * nearest whole unit, anything lower to the nearest quarter. So 19.87 → 20.00 and 2.85 → 2.75.
     */
    public static function round(string $amount): string
    {
        $amount = self::normalize($amount);
        $whole = self::roundHalfUp($amount, 0, self::SCALE);

        if (bccomp($whole, '20', self::SCALE) >= 0) {
            return $whole;
        }

        $quarters = self::roundHalfUp(bcmul($amount, '4', self::WORK_SCALE), 0);

        return bcdiv($quarters, '4', self::SCALE);
    }

    /**
     * Rounds HALF_UP to two decimals and returns a string such as "1000.00".
     */
    public static function format(string|int|float $amount): string
    {
        return self::roundHalfUp(self::normalize($amount), self::SCALE);
    }

    /**
     * For people (emails): thousands separators and the dollar sign, e.g. "1,250.00 $".
     * Works on the string, never through a float.
     */
    public static function display(string|int $amount): string
    {
        $formatted = self::format((string) $amount);
        $negative = str_starts_with($formatted, '-');
        [$whole, $cents] = explode('.', ltrim($formatted, '-'));
        $grouped = ltrim(strrev(implode(',', str_split(strrev($whole), 3))), ',');

        return ($negative ? '-' : '').$grouped.'.'.$cents.' $';
    }

    /**
     * Rounds half away from zero to $scale decimals; the result is padded to $outScale (default $scale).
     */
    public static function roundHalfUp(string $amount, int $scale, ?int $outScale = null): string
    {
        $amount = self::normalize($amount);
        $outScale ??= $scale;

        $half = '0.'.str_repeat('0', $scale).'5';
        $adjusted = bccomp($amount, '0', self::WORK_SCALE) < 0
            ? bcsub($amount, $half, self::WORK_SCALE)
            : bcadd($amount, $half, self::WORK_SCALE);

        // bcadd with a lower scale truncates toward zero.
        $result = bcadd(bcadd($adjusted, '0', $scale), '0', $outScale);

        // Avoid "-0.00".
        return bccomp($result, '0', $outScale) === 0 ? bcadd('0', '0', $outScale) : $result;
    }

    private static function normalize(string|int|float $amount): string
    {
        if (is_float($amount)) {
            // Only for input coming from outside (e.g. JSON); never do arithmetic in float.
            $amount = rtrim(rtrim(sprintf('%.6F', $amount), '0'), '.');
        }

        $amount = (string) $amount;

        if (! preg_match('/^-?\d+(\.\d+)?$/', $amount)) {
            throw new InvalidArgumentException("Invalid money amount [{$amount}].");
        }

        return $amount;
    }
}
