<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * An image small enough to be re-encoded within production's memory (256 MB): a small file can hold
 * a huge picture. Phone photos of 24 megapixels pass.
 */
class MaxPixels implements ValidationRule
{
    public const MAX_MEGAPIXELS = 25;

    public const MAX_SIDE = 7000;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $size = $value instanceof UploadedFile ? @getimagesize($value->getRealPath()) : false;

        if ($size === false || max($size[0], $size[1]) > self::MAX_SIDE || self::MAX_MEGAPIXELS * 1_000_000 < $size[0] * $size[1]) {
            $fail('media.too_many_pixels')->translate(['megapixels' => self::MAX_MEGAPIXELS, 'side' => self::MAX_SIDE]);
        }
    }
}
