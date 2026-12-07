<?php

namespace App\Jobs;

use App\Models\Product;
use App\Services\ProductDisplayService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Rebuilds the search text (with the other derived columns) of a brand's products after the
 * brand was renamed.
 */
class RecomputeBrandProducts implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $brandId) {}

    public function handle(ProductDisplayService $display): void
    {
        Product::query()->where('brand_id', $this->brandId)->chunkById(200, function ($products) use ($display): void {
            foreach ($products as $product) {
                $display->recompute($product);
            }
        });
    }
}
