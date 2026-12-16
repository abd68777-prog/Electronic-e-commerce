<?php

namespace App\Support;

/**
 * District names as customers type them, for comparing only: SearchNormalizer's letters and spaces,
 * without «ال» at the start of a word, so «مزة», «المزه» and « المزة » are one name.
 */
final class DistrictName
{
    public static function key(string $text): string
    {
        $words = explode(' ', SearchNormalizer::normalize($text));

        return implode(' ', array_map(fn (string $word) => preg_replace('/^ال(?=.{2})/u', '', $word), $words));
    }

    /**
     * The text without extra spaces, as shown.
     */
    public static function tidy(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }
}
