<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Unique URL slugs for catalog tables.
 */
final class Slug
{
    /**
     * Slugifies the first non-empty source and adds -2, -3, … until the slug is free in the table.
     * Falls back to "{fallback}-{n}" when the source has no Latin characters left after slugging.
     *
     * @param  list<string|null>  $sources  In order of preference (e.g. name_en, then name_ar)
     */
    public static function unique(string $table, array $sources, string $fallback, ?int $ignoreId = null): string
    {
        $base = '';

        foreach ($sources as $source) {
            $base = Str::slug((string) $source);

            if ($base !== '') {
                break;
            }
        }

        $base = Str::limit($base !== '' ? $base : $fallback, 120, '');
        $taken = fn (string $slug): bool => DB::table($table)
            ->where('slug', $slug)
            ->when($ignoreId, fn ($query) => $query->where('id', '!=', $ignoreId))
            ->exists();

        if ($base !== $fallback && ! $taken($base)) {
            return $base;
        }

        $suffix = $base === $fallback ? 1 : 2;

        while ($taken("{$base}-{$suffix}")) {
            $suffix++;
        }

        return "{$base}-{$suffix}";
    }
}
