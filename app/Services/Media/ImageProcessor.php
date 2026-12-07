<?php

namespace App\Services\Media;

use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\ImageManager;

/**
 * Turns an uploaded jpeg, png or webp into WebP files: EXIF orientation applied, then every
 * metadata stripped, scaled down to a maximum width and never up.
 */
class ImageProcessor
{
    public const QUALITY = 80;

    /** The image types accepted anywhere, checked on the real content (getimagesize). */
    public const ALLOWED_TYPES = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP];

    public const MAX_KILOBYTES = 5120;

    private readonly ImageManager $manager;

    public function __construct()
    {
        $this->manager = new ImageManager(Driver::class, autoOrientation: true, strip: true);
    }

    /**
     * Whether the file's content (not its name or sent MIME) is an allowed image.
     */
    public static function isAllowedImage(string $absolutePath): bool
    {
        $info = @getimagesize($absolutePath);

        return $info !== false && in_array($info[2], self::ALLOWED_TYPES, true);
    }

    /**
     * One WebP per width, largest first. Keys are those of $widths.
     *
     * @param  array<string, int>  $widths  e.g. ['lg' => 1600, 'md' => 800, 'sm' => 320]
     * @return array<string, array{contents: string, width: int, height: int}>
     */
    public function toWebp(string $absolutePath, array $widths): array
    {
        arsort($widths);
        $image = $this->manager->decodePath($absolutePath);
        $results = [];

        foreach ($widths as $key => $width) {
            $image->scaleDown(width: $width);

            $results[$key] = [
                'contents' => $image->encode(new WebpEncoder(self::QUALITY, strip: true))->toString(),
                'width' => $image->width(),
                'height' => $image->height(),
            ];
        }

        return $results;
    }
}
