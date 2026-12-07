<?php

namespace App\Rules;

use App\Services\Media\ImageProcessor;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * A jpeg, png or webp image, judged by its content (getimagesize), never by its extension or
 * the MIME type the client sent.
 */
class AllowedImage implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile || ! $value->isValid() || ! ImageProcessor::isAllowedImage($value->getRealPath())) {
            $fail('media.invalid_image')->translate();
        }
    }
}
