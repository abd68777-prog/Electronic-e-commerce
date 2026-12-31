<?php

namespace App\Support;

/**
 * Hides customers' data in a text that leaves the server for the developers' monitoring: the values
 * of a failed query, phone numbers, emails and IP addresses. Also the bot's token, which is part of
 * every Telegram address (MON2).
 */
final class PersonalData
{
    private const MASKS = [
        '~/bot\d+:[\w\-]+~' => '/bot[token]',
        // A QueryException ends with the whole query, its values filled in.
        '/, SQL: .*$/su' => ')',
        // "Duplicate entry 'x' for key ...", "Incorrect string value: 'x' for column ..."
        "/\\b(entry|value:?) '.*?'(?= for )/su" => "$1 '[value]'",
        '/[\w.+\-]+@[\w\-]+(?:\.[\w\-]+)+/u' => '[email]',
        '/(?<![\w.])(?:\+|00|0|963|9)(?:[\s\-]?\d){7,14}(?!\w)/u' => '[phone]',
        '/(?<![\w.])\d{1,3}(?:\.\d{1,3}){3}(?![\w.])/' => '[ip]',
    ];

    public static function mask(string $text): string
    {
        // Text that is not valid UTF-8 cannot be searched, so none of it is kept.
        return preg_replace(array_keys(self::MASKS), array_values(self::MASKS), $text) ?? '[hidden]';
    }

    /**
     * Masks every text inside an array, at any depth. Objects are replaced by their class.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    public static function maskAll(array $values): array
    {
        return array_map(fn (mixed $value): mixed => match (true) {
            is_string($value) => self::mask($value),
            is_array($value) => self::maskAll($value),
            is_object($value) => $value::class,
            default => $value,
        }, $values);
    }
}
