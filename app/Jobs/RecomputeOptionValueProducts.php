<?php

namespace App\Jobs;

use App\Models\Product;
use App\Services\ProductDisplayService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Rebuilds the search text of the products whose variants use
 * an option value, after the value was renamed.
 */
class RecomputeOptionValueProducts implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $optionValueId) {}

    public function handle(ProductDisplayService $display): void
    {
        $display->refreshSearchText(Product::query()->whereHas('variants.values', fn (Builder $values) => $values->whereKey($this->optionValueId)));
    }
}
