<?php

namespace App\Services\Storefront;

use App\Models\Product;
use App\Support\SearchNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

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

        $key = 'search-suggest:'.app()->getLocale().':'.md5(SearchNormalizer::normalize($query));

        return Cache::remember($key, self::SUGGEST_CACHE_SECONDS, $load);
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
