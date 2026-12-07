<?php

namespace App\Jobs;

use App\Models\ProductImage;
use App\Services\Catalog\ProductImageService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Makes the three WebP sizes of an uploaded product image (see ProductImageService::process).
 */
class ProcessProductImage implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly int $imageId) {}

    public function handle(ProductImageService $images): void
    {
        $image = ProductImage::query()->find($this->imageId);

        if ($image !== null && $image->isProcessing()) {
            $images->process($image);
        }
    }
}
