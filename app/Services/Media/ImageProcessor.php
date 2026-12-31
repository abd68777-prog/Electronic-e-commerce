<?php

namespace App\Services\Media;

use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\ImageManager;

/**
 * Turns an uploaded jpeg, png or webp into WebP files: EXIF orientation applied, then every
 * metadata stripped, scaled down to a maximum width and never up. It is scaled before it is turned:
 * turning a full-size phone photo takes more memory than production allows.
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
        $this->manager = new ImageManager(Driver::class, autoOrientation: false, strip: true);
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

        // Orientations 5 to 8 lie on their side: their height becomes the width.
        $isSideways = in_array((int) $image->exif('IFD0.Orientation'), [5, 6, 7, 8], true);
        $largest = reset($widths);
        $image = ($isSideways ? $image->scaleDown(height: $largest) : $image->scaleDown(width: $largest))->orient();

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
