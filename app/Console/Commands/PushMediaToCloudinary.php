<?php

namespace App\Console\Commands;

use App\Models\ProductImage;
use App\Services\Media\CloudinaryClient;
use App\Services\Media\CloudinaryMediaStore;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Copies the public images of the local disk to Cloudinary under the same keys, before switching
 * MEDIA_DRIVER to cloudinary: every general upload (uploads/…) and the largest file of every
 * processed product image ({path_base}-lg.webp → {path_base}). Safe to run again (it overwrites).
 */
#[Signature('media:push-to-cloudinary')]
#[Description('Upload the public images on the local disk to Cloudinary under the same keys')]
class PushMediaToCloudinary extends Command
{
    public function handle(CloudinaryClient $client): int
    {
        $store = new CloudinaryMediaStore($client, (string) config('smartlife.media.cloudinary.folder'));
        $disk = Storage::disk('public');
        $pushed = 0;
        $missing = 0;

        foreach ($disk->allFiles('uploads') as $path) {
            $store->put($path, $disk->get($path));
            $pushed++;
        }

        ProductImage::query()->processed()->select(['id', 'path_base'])->chunkById(200, function ($images) use ($store, $disk, &$pushed, &$missing): void {
            foreach ($images as $image) {
                $largest = "{$image->path_base}-lg.webp";

                if (! $disk->exists($largest)) {
                    $missing++;

                    continue;
                }

                $store->put("{$image->path_base}.webp", $disk->get($largest));
                $pushed++;
            }
        });

        $this->info("Pushed {$pushed} images to Cloudinary".($missing > 0 ? ", {$missing} product images had no local file." : '.'));

        return self::SUCCESS;
    }
}
