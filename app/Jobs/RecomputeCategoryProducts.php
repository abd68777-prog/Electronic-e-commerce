<?php

namespace App\Jobs;

use App\Models\Category;
use App\Models\Product;
use App\Services\ProductDisplayService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Recomputes the display columns of every product in a category and its subcategories,
 * after the category's wholesale discount, minimum quantity or name changed.
 */
class RecomputeCategoryProducts implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $categoryId) {}

    public function handle(ProductDisplayService $display): void
    {
        $categoryIds = Category::query()
            ->whereKey($this->categoryId)
            ->orWhere('parent_id', $this->categoryId)
            ->pluck('id');

        Product::query()->whereIn('category_id', $categoryIds)->chunkById(200, function ($products) use ($display): void {
            foreach ($products as $product) {
                $display->recompute($product);
            }
        });
    }
}
