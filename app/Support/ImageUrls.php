<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

/**
 * Builds the contract's Image object ({sm, md, lg, width, height}).
 */
final class ImageUrls
{
    /**
     * A general upload (category image, brand logo…) is a single WebP file on the public disk
     * (see /admin/uploads), so all three sizes point to the same URL.
     *
     * @return array{sm: string, md: string, lg: string, width: null, height: null}|null
     */
    public static function fromUpload(?string $path): ?array
    {
        if ($path === null || $path === '') {
            return null;
        }

        $url = Storage::disk('public')->url($path);

        return ['sm' => $url, 'md' => $url, 'lg' => $url, 'width' => null, 'height' => null];
    }
}
