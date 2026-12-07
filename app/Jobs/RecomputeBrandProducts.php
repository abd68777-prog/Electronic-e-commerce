<?php

namespace App\Jobs;

use App\Models\Product;
use App\Services\ProductDisplayService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Rebuilds the search text of a brand's products after the
 * brand was renamed.
 */
class RecomputeBrandProducts implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $brandId) {}

    public function handle(ProductDisplayService $display): void
    {
        $display->refreshSearchText(Product::query()->where('brand_id', $this->brandId));
    }
}
