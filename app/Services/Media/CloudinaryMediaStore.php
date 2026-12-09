<?php

namespace App\Services\Media;

use Illuminate\Support\Str;

/**
 * Public images on Cloudinary, under CLOUDINARY_FOLDER. Each image is stored once as WebP (public
 * id = folder/key without .webp); the sizes are delivery transformations that stay WebP
 * (f_webp,q_auto,c_limit,w_…), never wider than the stored file.
 */
class CloudinaryMediaStore implements MediaStore
{
    public function __construct(
        private readonly CloudinaryClient $client,
        private readonly string $folder,
    ) {}

    public function resizesOnDelivery(): bool
    {
        return true;
    }

    public function put(string $key, string $contents): void
    {
        $file = tempnam(sys_get_temp_dir(), 'media');

        try {
            file_put_contents($file, $contents);
            $this->client->upload($file, $this->publicId($key));
        } finally {
            @unlink($file);
        }
    }

    public function url(string $key, ?int $width = null): string
    {
        $transformation = 'f_webp,q_auto'.($width === null ? '' : ",c_limit,w_{$width}");

        return $this->urlPrefix().$transformation.'/'.$this->publicId($key);
    }

    public function exists(string $key): bool
    {
        return $this->client->exists($this->publicId($key));
    }

    public function copy(string $from, string $to): void
    {
        if ($this->exists($from)) {
            $this->client->upload($this->urlPrefix().$this->publicId($from).'.webp', $this->publicId($to));
        }
    }

    public function delete(array $keys): void
    {
        if ($keys !== []) {
            $this->client->destroy(array_values(array_map(fn (string $key) => $this->publicId($key), $keys)));
        }
    }

    public function urlPrefix(): string
    {
        return 'https://res.cloudinary.com/'.$this->client->cloudName().'/image/upload/';
    }

    public function publicId(string $key): string
    {
        return ltrim($this->folder.'/'.Str::replaceEnd('.webp', '', ltrim($key, '/')), '/');
    }
}
