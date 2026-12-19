<?php

namespace App\Services\Media;

use App\Models\OptionValue;
use App\Models\ProductImage;
use GdImage;
use Illuminate\Support\Collection;

/**
 * The files of the demo products' pictures (path_base under demo/), drawn here with GD: a device
 * in the colour of the picture's value (or one from a palette) and the product's English name.
 * Written to the local disk only (MEDIA_DRIVER=local): nothing demo is ever sent to Cloudinary.
 */
class DemoProductImages
{
    public const PREFIX = 'demo/';

    /** Square, in pixels: enough for a demo, and quick to draw on every seed. */
    public const SIZE = 800;

    /** @var list<string> */
    private const PALETTE = ['#1E3A5F', '#0F766E', '#7C3AED', '#B45309', '#9F1239', '#334155'];

    public function __construct(
        private readonly MediaStore $store,
        private readonly ProductImageFiles $files,
    ) {}

    /**
     * Whether demo pictures can be written: only on the local disk.
     */
    public function canWrite(): bool
    {
        return $this->store instanceof LocalMediaStore;
    }

    /**
     * Writes the files of every demo picture in the database (each path_base once). Safe to run
     * again: it overwrites.
     *
     * @return int The number of pictures written
     */
    public function writeAll(): int
    {
        if (! $this->canWrite()) {
            return 0;
        }

        $groups = ProductImage::query()
            ->where('path_base', 'like', self::PREFIX.'%')
            ->with(['product:id,name_en', 'values:id,name_en,color_hex'])
            ->orderBy('id')
            ->get()
            ->groupBy('path_base');

        foreach ($groups as $pathBase => $images) {
            /** @var Collection<int, ProductImage> $images */
            $first = $images->first();
            $sharedByProducts = $images->pluck('product_id')->unique()->count() > 1;

            $this->write(
                (string) $pathBase,
                $sharedByProducts ? 'Smart Life' : (string) ($first->product->name_en ?? 'Smart Life'),
                $first->values->map(fn (OptionValue $value): string => (string) $value->name_en)->implode(' / '),
                $first->values->pluck('color_hex')->filter()->first(),
            );
        }

        return $groups->count();
    }

    /**
     * @return array{width: int, height: int}
     */
    public function write(string $pathBase, string $title, string $subtitle = '', ?string $hex = null): array
    {
        $source = tempnam(sys_get_temp_dir(), 'demo-image');
        $canvas = $this->draw($title, $subtitle, $hex ?? self::PALETTE[crc32($pathBase) % count(self::PALETTE)]);
        imagepng($canvas, $source, 1);

        try {
            return $this->files->write($pathBase, $source);
        } finally {
            @unlink($source);
        }
    }

    private function draw(string $title, string $subtitle, string $hex): GdImage
    {
        $size = self::SIZE;
        $canvas = imagecreatetruecolor($size, $size);
        [$red, $green, $blue] = $this->rgb($hex);

        $tint = fn (int $channel): int => (int) round($channel * 0.12 + 255 * 0.88);
        imagefilledrectangle($canvas, 0, 0, $size - 1, $size - 1, (int) imagecolorallocate($canvas, $tint($red), $tint($green), $tint($blue)));

        $border = (int) imagecolorallocate($canvas, 120, 128, 140);
        $body = (int) imagecolorallocate($canvas, $red, $green, $blue);
        $at = fn (int $position): int => intdiv($position * $size, 1600);
        $this->roundedRectangle($canvas, $at(480), $at(220), $at(1120), $at(1180), $at(90), $border);
        $this->roundedRectangle($canvas, $at(488), $at(228), $at(1112), $at(1172), $at(82), $body);

        $ink = (int) imagecolorallocate($canvas, 31, 41, 55);
        $muted = (int) imagecolorallocate($canvas, 100, 110, 125);
        $this->text($canvas, 'DEMO', $at(60), $at(60), 2, $muted, center: false);
        $this->text($canvas, $title, 0, $at(1270), 3, $ink);

        if ($subtitle !== '') {
            $this->text($canvas, $subtitle, 0, $at(1420), 2, $muted);
        }

        return $canvas;
    }

    /**
     * GD's built-in font (9×15) scaled up, so no font file is needed.
     */
    private function text(GdImage $canvas, string $text, int $x, int $y, int $scale, int $color, bool $center = true): void
    {
        $text = mb_substr(preg_replace('/[^\x20-\x7E]/', '', $text) ?? '', 0, 40);

        if ($text === '') {
            return;
        }

        $font = 5;
        $width = imagefontwidth($font) * strlen($text);
        $height = imagefontheight($font);
        $scale = max(1, min($scale, intdiv(self::SIZE * 9 / 10, $width)));

        $strip = imagecreatetruecolor($width, $height);
        $transparent = (int) imagecolorallocatealpha($strip, 0, 0, 0, 127);
        imagealphablending($strip, false);
        imagefill($strip, 0, 0, $transparent);
        imagestring($strip, $font, 0, 0, $text, $color);

        $targetX = $center ? intdiv(self::SIZE - $width * $scale, 2) : $x;
        imagealphablending($canvas, true);
        imagecopyresized($canvas, $strip, $targetX, $y, 0, 0, $width * $scale, $height * $scale, $width, $height);
    }

    private function roundedRectangle(GdImage $canvas, int $x1, int $y1, int $x2, int $y2, int $radius, int $color): void
    {
        imagefilledrectangle($canvas, $x1 + $radius, $y1, $x2 - $radius, $y2, $color);
        imagefilledrectangle($canvas, $x1, $y1 + $radius, $x2, $y2 - $radius, $color);

        foreach ([[$x1 + $radius, $y1 + $radius], [$x2 - $radius, $y1 + $radius], [$x1 + $radius, $y2 - $radius], [$x2 - $radius, $y2 - $radius]] as [$cx, $cy]) {
            imagefilledellipse($canvas, $cx, $cy, $radius * 2, $radius * 2, $color);
        }
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private function rgb(string $hex): array
    {
        $hex = ltrim($hex, '#');

        if (! preg_match('/^[0-9a-fA-F]{6}$/', $hex)) {
            $hex = ltrim(self::PALETTE[0], '#');
        }

        return [(int) hexdec(substr($hex, 0, 2)), (int) hexdec(substr($hex, 2, 2)), (int) hexdec(substr($hex, 4, 2))];
    }
}
