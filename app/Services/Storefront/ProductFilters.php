<?php

namespace App\Services\Storefront;

/**
 * The list filters of a store product listing (see the BrandFilter, PriceMin, PriceMax,
 * AvailableFilter, OffersFilter, BestSellersFilter, OptionFilter and ProductSort parameters of docs/openapi.yaml).
 */
final class ProductFilters
{
    public const SORTS = ['newest', 'price_asc', 'price_desc'];

    /** Search results add the relevance sort, their default. */
    public const SEARCH_SORTS = ['relevance', ...self::SORTS];

    /** The default order of best_sellers=1. Not a sort the store can send. */
    public const BEST_SELLERS_SORT = 'best_sellers';

    /**
     * @param  list<int>  $brandIds
     * @param  array<int, list<int>>  $options  value ids per option type id
     */
    public function __construct(
        public readonly array $brandIds = [],
        public readonly ?string $priceMin = null,
        public readonly ?string $priceMax = null,
        public readonly bool $availableOnly = false,
        public readonly array $options = [],
        public readonly string $sort = 'newest',
        public readonly bool $offersOnly = false,
        public readonly bool $bestSellersOnly = false,
    ) {}

    /**
     * @param  array<string, mixed>  $input  validated query input
     */
    public static function fromInput(array $input): self
    {
        $options = [];
        $bestSellersOnly = filter_var($input['best_sellers'] ?? false, FILTER_VALIDATE_BOOLEAN);

        foreach ((array) ($input['opt'] ?? []) as $typeId => $valueIds) {
            $valueIds = array_values(array_unique(array_map('intval', (array) $valueIds)));

            if ((int) $typeId > 0 && $valueIds !== []) {
                $options[(int) $typeId] = $valueIds;
            }
        }

        return new self(
            brandIds: array_values(array_unique(array_map('intval', (array) ($input['brand'] ?? [])))),
            priceMin: isset($input['price_min']) ? (string) $input['price_min'] : null,
            priceMax: isset($input['price_max']) ? (string) $input['price_max'] : null,
            availableOnly: filter_var($input['available'] ?? false, FILTER_VALIDATE_BOOLEAN),
            options: $options,
            sort: $input['sort'] ?? ($bestSellersOnly ? self::BEST_SELLERS_SORT : 'newest'),
            offersOnly: filter_var($input['offers'] ?? false, FILTER_VALIDATE_BOOLEAN),
            bestSellersOnly: $bestSellersOnly,
        );
    }

    public function withoutBrands(): self
    {
        return $this->with(['brandIds' => []]);
    }

    public function withoutPrice(): self
    {
        return $this->with(['priceMin' => null, 'priceMax' => null]);
    }

    public function withoutOptions(): self
    {
        return $this->with(['options' => []]);
    }

    /**
     * The same filters with some of them replaced.
     *
     * @param  array<string, mixed>  $changes
     */
    private function with(array $changes): self
    {
        return new self(...[...get_object_vars($this), ...$changes]);
    }
}
