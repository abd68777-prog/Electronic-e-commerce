<?php

namespace App\Jobs;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Recomputes the display columns of every product in a category and its subcategories,
 * after the category's wholesale discount or minimum quantity changed.
 */
class RecomputeCategoryProducts implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $categoryId) {}

    public function handle(): void
    {
        $categoryIds = Category::query()
            ->whereKey($this->categoryId)
            ->orWhere('parent_id', $this->categoryId)
            ->pluck('id');

        Product::query()->whereIn('category_id', $categoryIds)->chunkById(200, function ($products): void {
            foreach ($products as $product) {
                // TODO(T10): app(ProductDisplayService::class)->refresh($product);
            }
        });
    }
}
