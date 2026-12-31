<?php

namespace App\Services\Storefront;

use App\Jobs\RevalidateStorefront;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Collects the storefront cache tags a request or a queued job touches, and sends them in one
 * RevalidateStorefront job when it ends (AppServiceProvider). A tag counts only once its
 * transaction commits, so a rolled back change sends nothing.
 *
 * Tags: product:{id}, category:{id}, brand:{id}, home, page:{key}, settings.
 */
class RevalidateBuffer
{
    /** @var array<string, true> */
    private array $tags = [];

    /** @var list<int>|null The products on the home page, read once */
    private ?array $homeProductIds = null;

    public function add(string ...$tags): void
    {
        DB::afterCommit(function () use ($tags): void {
            foreach ($tags as $tag) {
                $this->tags[$tag] = true;
            }
        });
    }

    /**
     * A product's own page, its category (and the parent), its brand, and the home page when it
     * was shown or hidden, or is visible and featured, on one of the home page's lists or reviews, or just became
     * (un)available or (un)publishable. A hidden product is on no page but its own.
     */
    public function product(Product $product, bool $visibilityChanged = false): void
    {
        $tags = ["product:{$product->id}", ...$this->categoryTags($product->category_id)];

        if ($product->brand_id !== null) {
            $tags[] = "brand:{$product->brand_id}";
        }

        $onHome = $product->is_visible
            && ($product->is_featured || $product->wasChanged(['is_publishable', 'published_at', 'is_available']) || in_array($product->id, $this->homeProductIds(), true));

        if ($visibilityChanged || $onHome) {
            $tags[] = 'home';
        }

        $this->add(...$tags);
    }

    /**
     * Only the product pages, for a change that shows nowhere else (an option value's name).
     *
     * @param  list<int>  $productIds
     */
    public function productPages(array $productIds): void
    {
        $this->add(...array_map(fn (int $id) => "product:{$id}", $productIds));
    }

    /**
     * category:{id} and category:{parent_id}.
     *
     * @return list<string>
     */
    public function categoryTags(?int $categoryId): array
    {
        if ($categoryId === null) {
            return [];
        }

        $parentId = Category::query()->whereKey($categoryId)->value('parent_id');

        return array_values(array_filter(["category:{$categoryId}", $parentId === null ? null : "category:{$parentId}"]));
    }

    /**
     * @return list<string>
     */
    public function pending(): array
    {
        return array_keys($this->tags);
    }

    /**
     * Sends the collected tags in one job (when STORE_REVALIDATE_URL is set) and forgets our own
     * cached sitemap.
     */
    public function flush(): void
    {
        if ($this->tags === []) {
            return;
        }

        $tags = array_keys($this->tags);
        $this->tags = [];
        $this->homeProductIds = null;

        Cache::forget(ContentService::SITEMAP_CACHE_KEY);

        if (filled(config('smartlife.revalidate.url'))) {
            RevalidateStorefront::dispatch($tags);
        }
    }

    /**
     * @return list<int>
     */
    private function homeProductIds(): array
    {
        return $this->homeProductIds ??= app(CatalogPageService::class)->homeProductIds();
    }
}
