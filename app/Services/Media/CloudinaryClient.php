<?php

namespace App\Services\Media;

use Cloudinary\Api\Exception\NotFound;
use Cloudinary\Cloudinary;
use RuntimeException;

/**
 * The few Cloudinary API calls the store needs, over the official SDK. Configured by
 * CLOUDINARY_URL (cloudinary://API_KEY:API_SECRET@CLOUD_NAME); tests swap it for a fake.
 */
class CloudinaryClient
{
    private ?Cloudinary $sdk = null;

    public function __construct(private readonly ?string $url) {}

    public function cloudName(): string
    {
        $cloud = $this->url === null ? null : parse_url($this->url, PHP_URL_HOST);

        if (! is_string($cloud) || $cloud === '') {
            throw new RuntimeException('CLOUDINARY_URL must be set (cloudinary://API_KEY:API_SECRET@CLOUD_NAME) when MEDIA_DRIVER=cloudinary.');
        }

        return $cloud;
    }

    /**
     * Uploads a local file or a remote URL as an image with this public id (replacing it).
     */
    public function upload(string $file, string $publicId): void
    {
        $this->sdk()->uploadApi()->upload($file, [
            'public_id' => $publicId,
            'resource_type' => 'image',
            'overwrite' => true,
            'invalidate' => true,
        ]);
    }

    public function exists(string $publicId): bool
    {
        try {
            $this->sdk()->adminApi()->asset($publicId);

            return true;
        } catch (NotFound) {
            return false;
        }
    }

    /**
     * @param  list<string>  $publicIds
     */
    public function destroy(array $publicIds): void
    {
        foreach (array_chunk($publicIds, 100) as $chunk) {
            $this->sdk()->adminApi()->deleteAssets($chunk, ['invalidate' => true]);
        }
    }

    private function sdk(): Cloudinary
    {
        $this->cloudName();

        return $this->sdk ??= new Cloudinary($this->url);
    }
}
