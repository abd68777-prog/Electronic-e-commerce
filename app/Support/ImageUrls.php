<?php

namespace App\Support;

use App\Services\Media\MediaStore;
use App\Services\Media\ProductImageFiles;

/**
 * Builds the contract's Image object ({sm, md, lg, width, height}) from the media store.
 */
final class ImageUrls
{
    /**
     * A general upload (category image, brand logo…) is a single WebP (see /admin/uploads). On the
     * local disk the three sizes are the same URL; Cloudinary scales it to 320, 800 and 1600 at most.
     * width and height are the stored file's when its name carries them (UploadService), else null.
     *
     * @return array{sm: string, md: string, lg: string, width: int|null, height: int|null}|null
     */
    public static function fromUpload(?string $path): ?array
    {
        if ($path === null || $path === '') {
            return null;
        }

        $store = app(MediaStore::class);
        $sizes = ProductImageFiles::SIZES;
        $hasSize = preg_match('/-(\d+)x(\d+)\.webp$/', $path, $size) === 1;

        return [
            'sm' => $store->url($path, $sizes['sm']),
            'md' => $store->url($path, $sizes['md']),
            'lg' => $store->url($path, $sizes['lg']),
            'width' => $hasSize ? (int) $size[1] : null,
            'height' => $hasSize ? (int) $size[2] : null,
        ];
    }

    /**
     * A product image by its path_base (ProductImageFiles); width and height are the largest file's.
     *
     * @return array{sm: string, md: string, lg: string, width: int|null, height: int|null}
     */
    public static function fromBase(string $pathBase, ?int $width = null, ?int $height = null): array
    {
        return [...app(ProductImageFiles::class)->urls($pathBase), 'width' => $width, 'height' => $height];
    }

    /**
     * One URL for a single uploaded file (store logo, ShamCash QR), at its stored size.
     */
    public static function file(?string $path): ?string
    {
        return $path === null || $path === '' ? null : app(MediaStore::class)->url($path);
    }
}
