<?php

namespace App\Rules;

use App\Services\Media\MediaStore;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A path returned by POST /admin/uploads for one purpose: uploads/{purpose}/…, present in the
 * media store.
 */
class UploadedPath implements ValidationRule
{
    public function __construct(private readonly string $purpose) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $valid = is_string($value)
            && str_starts_with($value, "uploads/{$this->purpose}/")
            && ! str_contains($value, '..')
            && app(MediaStore::class)->exists($value);

        if (! $valid) {
            $fail('media.upload_missing')->translate();
        }
    }
}
