<?php

namespace App\Services\Storefront;

use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;

/**
 * The relevance order of a search: an exact model number first, then the FULLTEXT match score.
 * The model number is compared (letters and digits only, so "SM-A55", "sm a55" and "sma55" are the same model).
 */
final class Relevance
{
    public function __construct(
        private readonly string $against,
        private readonly string $compactQuery,
    ) {}

    /**
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function orderBy(Builder $query): Builder
    {
        // Two separate orderings: MySQL's MATCH score can overflow a DOUBLE when added to.
        return $query
            ->orderByRaw("LOWER(REGEXP_REPLACE(COALESCE(products.model_number, ''), '[^[:alnum:]]', '')) = ? desc", [$this->compactQuery])
            ->orderByRaw('MATCH(products.search_text) AGAINST(? IN BOOLEAN MODE) desc', [$this->against]);
    }
}
