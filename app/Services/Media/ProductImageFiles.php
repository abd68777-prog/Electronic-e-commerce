<?php

namespace App\Services\Media;

/**
 * The files of one product image, named after its path_base. A store that resizes on delivery
 * (Cloudinary) keeps one WebP ({path_base}.webp, at most 1600 wide); the local disk keeps three
 * ({path_base}-{lg|md|sm}.webp at 1600, 800 and 320).
 */
class ProductImageFiles
{
    /** Widths of the sizes the contract's Image object has. */
    public const SIZES = ['lg' => 1600, 'md' => 800, 'sm' => 320];

    public function __construct(
        private readonly MediaStore $store,
        private readonly ImageProcessor $processor,
    ) {}

    /**
     * Writes the WebP files from an original image file.
     *
     * @return array{width: int, height: int} Of the largest file
     */
    public function write(string $pathBase, string $sourcePath): array
    {
        $widths = $this->store->resizesOnDelivery() ? ['lg' => self::SIZES['lg']] : self::SIZES;
        $results = $this->processor->toWebp($sourcePath, $widths);

        foreach ($results as $size => $result) {
            $this->store->put($this->key($pathBase, $size), $result['contents']);
        }

        return ['width' => $results['lg']['width'], 'height' => $results['lg']['height']];
    }

    public function copy(string $from, string $to): void
    {
        foreach ($this->sizes() as $size) {
            $this->store->copy($this->key($from, $size), $this->key($to, $size));
        }
    }

    public function delete(string ...$pathBases): void
    {
        $keys = [];

        foreach ($pathBases as $pathBase) {
            foreach ($this->sizes() as $size) {
                $keys[] = $this->key($pathBase, $size);
            }
        }

        $this->store->delete($keys);
    }

    /**
     * @return array{sm: string, md: string, lg: string}
     */
    public function urls(string $pathBase): array
    {
        $urls = [];

        foreach (['sm', 'md', 'lg'] as $size) {
            $urls[$size] = $this->store->resizesOnDelivery()
                ? $this->store->url($this->key($pathBase, 'lg'), self::SIZES[$size])
                : $this->store->url($this->key($pathBase, $size));
        }

        return $urls;
    }

    /**
     * @return list<string>
     */
    private function sizes(): array
    {
        return $this->store->resizesOnDelivery() ? ['lg'] : array_keys(self::SIZES);
    }

    private function key(string $pathBase, string $size): string
    {
        return $this->store->resizesOnDelivery() ? "{$pathBase}.webp" : "{$pathBase}-{$size}.webp";
    }
}
