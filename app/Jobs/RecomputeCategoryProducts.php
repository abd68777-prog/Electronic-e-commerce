<?php

namespace App\Jobs;

use App\Models\Category;
use App\Models\Product;
use App\Services\ProductDisplayService;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Recomputes the display columns of every product in a category and its subcategories,
 * after the category's wholesale discount, minimum quantity or name changed. In batches of 200;
 * each product's storefront tags go out when the job ends (RevalidateBuffer).
 *
 * One queued run per category and kind: a second edit before it starts adds nothing, since the
 * job reads the category when it runs (an edit while it runs queues a new one). Not retried: a
 * rerun comes with the next edit of the category.
 */
class RecomputeCategoryProducts implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /**
     * @param  bool  $pricesChanged  The wholesale fields changed: recompute everything, not only the search text.
     */
    public function __construct(public readonly int $categoryId, public readonly bool $pricesChanged = true) {}

    public function uniqueId(): string
    {
        return $this->categoryId.'-'.(int) $this->pricesChanged;
    }

    public function handle(ProductDisplayService $display): void
    {
        $categoryIds = Category::query()
            ->whereKey($this->categoryId)
            ->orWhere('parent_id', $this->categoryId)
            ->pluck('id');

        if (! $this->pricesChanged) {
            $display->refreshSearchText(Product::query()->whereIn('category_id', $categoryIds));

            return;
        }

        Product::query()->whereIn('category_id', $categoryIds)->chunkById(200, function ($products) use ($display): void {
            foreach ($products as $product) {
                $display->recompute($product);
            }
        });
    }
}
