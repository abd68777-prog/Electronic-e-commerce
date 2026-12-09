<?php

namespace App\Services\Media;

/**
 * Where the public images live (MEDIA_DRIVER): the server's public disk (local) or Cloudinary.
 * Keys are the paths saved in the database (uploads/{purpose}/{uuid}.webp, products/{id}/{uuid}…).
 * Private files (receipts, commercial register images) never go through here.
 */
interface MediaStore
{
    /**
     * Whether the store makes the sizes when it delivers an image, so a product image is one
     * stored file ({path_base}.webp) instead of three ({path_base}-{sm|md|lg}.webp).
     */
    public function resizesOnDelivery(): bool;

    public function put(string $key, string $contents): void;

    /**
     * The public URL; $width asks for that width at most (only when resizesOnDelivery()).
     */
    public function url(string $key, ?int $width = null): string;

    public function exists(string $key): bool;

    /**
     * Copies a stored file; a missing one is skipped.
     */
    public function copy(string $from, string $to): void;

    /**
     * @param  list<string>  $keys
     */
    public function delete(array $keys): void;

    /**
     * Every URL of this store starts with it (images in editor HTML must).
     */
    public function urlPrefix(): string;
}
