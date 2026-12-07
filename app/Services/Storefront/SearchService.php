<?php

namespace App\Services\Storefront;

use App\Enums\VariantStatus;
use App\Models\Product;
use App\Models\Variant;
use App\Services\Catalog\VariantService;
use App\Support\SearchNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Store search over products.search_text (FULLTEXT, ngram parser). The query is normalized like
 * the stored text; one-letter words are dropped. Every word is required ("+word*"); when that
 * finds nothing, any word is enough ("word*").
 */
class SearchService
{
    public const SUGGESTIONS = 8;

    public const SUGGEST_CACHE_SECONDS = 60;

    public function __construct(private readonly ProductListingService $listing) {}

    /**
     * The visible products matching $query, with the relevance used to sort them.
     *
     * @return array{0: Builder<Product>, 1: Relevance}
     */
    public function scope(string $query): array
    {
        $words = SearchNormalizer::queryWords($query);
        $compact = SearchNormalizer::compact($query);

        if ($words === []) {
            return [Product::query()->visibleInStore()->whereRaw('1 = 0'), new Relevance('', $compact)];
        }

        $against = implode(' ', array_map(fn (string $word) => "+{$word}*", $words));

        if (! $this->matching($against)->exists()) {
            $against = implode(' ', array_map(fn (string $word) => "{$word}*", $words));
        }

        return [$this->matching($against), new Relevance($against, $compact)];
    }

    /**
     * Up to 8 products, the available and most relevant first. Cached for a minute per normalized
     * query and language, except for approved traders, whose prices differ.
     *
     * @return Collection<int, Product>
     */
    public function suggest(string $query, bool $approvedTrader): Collection
    {
        $load = function () use ($query): Collection {
            [$scope, $relevance] = $this->scope($query);

            return $this->listing->withCardRelations($relevance->orderBy($scope->orderByDesc('products.is_available')))
                ->orderByDesc('products.published_at')
                ->orderByDesc('products.id')
                ->limit(self::SUGGESTIONS)
                ->get();
        };

        if ($approvedTrader) {
            return $load();
        }

        // The cache keeps only the ids in order: it does not unserialize objects (cache.serializable_classes).
        $key = 'search-suggest-ids:'.app()->getLocale().':'.md5(SearchNormalizer::normalize($query));
        $ids = Cache::remember($key, self::SUGGEST_CACHE_SECONDS, fn (): array => $load()->modelKeys());

        if ($ids === []) {
            return new Collection;
        }

        $products = $this->listing->withCardRelations(Product::query()->visibleInStore()->whereKey($ids))->get()->keyBy('id');

        return new Collection(array_values(array_filter(array_map(fn (int $id) => $products->get($id), $ids))));
    }

    /**
     * The scanned barcode's active, retail-priced variant of a product shown in the store, or 404.
     * A code that is not 8 to 14 digits is 404 without a query. Carries no prices.
     *
     * @return array{product_slug: string, variant_id: int}
     */
    public function findByBarcode(string $code): array
    {
        if (preg_match(VariantService::BARCODE_PATTERN, $code) !== 1) {
            throw new NotFoundHttpException;
        }

        $variant = Variant::query()
            ->where('barcode', $code)
            ->where('status', VariantStatus::Active)
            ->whereNotNull('retail_price')
            ->whereHas('product', fn (Builder $product) => $product->visibleInStore())
            ->with('product:id,slug')
            ->firstOrFail();

        return ['product_slug' => $variant->product->slug, 'variant_id' => $variant->id];
    }

    /**
     * @return Builder<Product>
     */
    private function matching(string $against): Builder
    {
        return Product::query()
            ->visibleInStore()
            ->whereRaw('MATCH(products.search_text) AGAINST(? IN BOOLEAN MODE)', [$against]);
    }
}
