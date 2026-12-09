<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Storage;

/**
 * A path returned by POST /admin/uploads for one purpose: uploads/{purpose}/…, present on the
 * public disk.
 */
class UploadedPath implements ValidationRule
{
    public function __construct(private readonly string $purpose) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $valid = is_string($value)
            && str_starts_with($value, "uploads/{$this->purpose}/")
            && ! str_contains($value, '..')
            && Storage::disk('public')->exists($value);

        if (! $valid) {
            $fail('media.upload_missing')->translate();
        }
    }
}
