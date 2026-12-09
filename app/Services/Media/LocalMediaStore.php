<?php

namespace App\Services\Media;

use Illuminate\Support\Facades\Storage;

/**
 * The server's public disk (storage/app/public, served at APP_URL/storage). For development and
 * tests; product images are stored in their three sizes.
 */
class LocalMediaStore implements MediaStore
{
    public function resizesOnDelivery(): bool
    {
        return false;
    }

    public function put(string $key, string $contents): void
    {
        Storage::disk('public')->put($key, $contents);
    }

    public function url(string $key, ?int $width = null): string
    {
        return Storage::disk('public')->url($key);
    }

    public function exists(string $key): bool
    {
        return Storage::disk('public')->exists($key);
    }

    public function copy(string $from, string $to): void
    {
        if (Storage::disk('public')->exists($from)) {
            Storage::disk('public')->copy($from, $to);
        }
    }

    public function delete(array $keys): void
    {
        Storage::disk('public')->delete($keys);
    }

    public function urlPrefix(): string
    {
        return rtrim(Storage::disk('public')->url(''), '/').'/';
    }
}
