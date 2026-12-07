<?php

namespace App\Support;

/**
 * Normalizes text for search, the same way for stored text and for queries: removes Arabic
 * diacritics and tatweel, unifies alef forms, teh marbuta and alef maqsura, lowercases, and
 * keeps only letters, digits and hyphens.
 */
final class SearchNormalizer
{
    private const LETTERS = [
        'أ' => 'ا',
        'إ' => 'ا',
        'آ' => 'ا',
        'ة' => 'ه',
        'ى' => 'ي',
    ];

    public static function normalize(string $text): string
    {
        $text = preg_replace('/[\x{064B}-\x{0652}\x{0640}]/u', '', $text) ?? '';
        $text = mb_strtolower(strtr($text, self::LETTERS));
        $text = preg_replace('/[^\p{L}\p{N}\-]+/u', ' ', $text) ?? '';

        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }
}
