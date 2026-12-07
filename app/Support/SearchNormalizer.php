<?php

namespace App\Support;

/**
 * Normalizes text for search, the same way for stored text and for queries:
 *  - removes Arabic diacritics and tatweel, then lowercases;
 *  - unifies أ إ آ ٱ → ا, ة → ه, ى → ي, ؤ → و, ئ → ي;
 *  - turns Arabic-Indic and Persian digits into 0-9;
 *  - replaces everything that is not a letter or a digit with a space;
 *  - adds a joined form of model numbers: "SM-A55" gives "sm a55 sma55".
 */
final class SearchNormalizer
{
    private const LETTERS = [
        'أ' => 'ا',
        'إ' => 'ا',
        'آ' => 'ا',
        'ٱ' => 'ا',
        'ة' => 'ه',
        'ى' => 'ي',
        'ؤ' => 'و',
        'ئ' => 'ي',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ];

    public static function normalize(string $text): string
    {
        $text = preg_replace('/[\x{064B}-\x{0652}\x{0670}\x{0640}]/u', '', $text) ?? '';
        $text = mb_strtolower(strtr($text, self::LETTERS));

        $words = [];
        $joined = [];

        foreach (preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $chunk) {
            $parts = preg_split('/[^\p{L}\p{N}]+/u', $chunk, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            array_push($words, ...$parts);

            // A model number written with separators ("sm-a55", "a/b-12") is also stored joined.
            if (count($parts) > 1 && preg_match('/\p{N}/u', $chunk) === 1) {
                $joined[] = implode('', $parts);
            }
        }

        return implode(' ', array_merge($words, array_values(array_unique($joined))));
    }

    /**
     * The words of a query worth searching for: normalized, without one-letter words.
     *
     * @return list<string>
     */
    public static function queryWords(string $query): array
    {
        $words = array_filter(
            explode(' ', self::normalize($query)),
            fn (string $word) => mb_strlen($word) >= 2,
        );

        return array_values(array_unique($words));
    }

    /**
     * Letters and digits only, for comparing model numbers ("SM-A55" → "sma55").
     */
    public static function compact(string $text): string
    {
        return str_replace(' ', '', self::normalize(preg_replace('/[^\p{L}\p{N}]+/u', '', $text) ?? ''));
    }
}
