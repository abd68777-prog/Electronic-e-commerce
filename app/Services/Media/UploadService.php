<?php

namespace App\Services\Media;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * General admin uploads (editor images, category images, brand logos, banners, store logo,
 * ShamCash QR, customer reviews): one WebP on the public disk at uploads/{purpose}/{uuid}.webp. The returned path
 * is what a later form stores.
 */
class UploadService
{
    public const PURPOSES = ['editor', 'category', 'brand', 'banner', 'page', 'store_logo', 'shamcash_qr', 'testimonial'];

    /** Purposes whose file name carries the size (…-800x1900.webp), for ImageUrls::fromUpload(). */
    private const SIZED_PURPOSES = ['testimonial'];

    private const MAX_WIDTH = 1600;

    /** Small images that never need the full width. */
    private const SMALL_PURPOSES = ['store_logo', 'shamcash_qr'];

    private const SMALL_MAX_WIDTH = 800;

    public function __construct(
        private readonly ImageProcessor $processor,
        private readonly MediaStore $store,
    ) {}

    /**
     * @return array{path: string, url: string}
     */
    public function store(UploadedFile $file, string $purpose): array
    {
        $width = in_array($purpose, self::SMALL_PURPOSES, true) ? self::SMALL_MAX_WIDTH : self::MAX_WIDTH;
        $result = $this->processor->toWebp($file->getRealPath(), ['image' => $width])['image'];

        $size = in_array($purpose, self::SIZED_PURPOSES, true) ? "-{$result['width']}x{$result['height']}" : '';
        $path = "uploads/{$purpose}/".Str::uuid().$size.'.webp';
        $this->store->put($path, $result['contents']);

        return ['path' => $path, 'url' => $this->store->url($path)];
    }
}
