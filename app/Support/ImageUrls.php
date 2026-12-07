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

    /**
     * A product image is three WebP files on the public disk: {path_base}-{sm|md|lg}.webp
     * (widths 320, 800, 1600); width and height are those of the lg file.
     *
     * @return array{sm: string, md: string, lg: string, width: int|null, height: int|null}
     */
    public static function fromBase(string $pathBase, ?int $width = null, ?int $height = null): array
    {
        $disk = Storage::disk('public');

        return [
            'sm' => $disk->url("{$pathBase}-sm.webp"),
            'md' => $disk->url("{$pathBase}-md.webp"),
            'lg' => $disk->url("{$pathBase}-lg.webp"),
            'width' => $width,
            'height' => $height,
        ];
    }
}
