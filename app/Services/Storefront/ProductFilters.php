<?php

namespace App\Services\Storefront;

/**
 * The list filters of a store product listing (see the BrandFilter, PriceMin, PriceMax,
 * AvailableFilter, OptionFilter and ProductSort parameters of docs/openapi.yaml).
 */
final class ProductFilters
{
    public const SORTS = ['newest', 'price_asc', 'price_desc'];

    /** Search results add the relevance sort, their default. */
    public const SEARCH_SORTS = ['relevance', ...self::SORTS];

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
    ) {}

    /**
     * @param  array<string, mixed>  $input  validated query input
     */
    public static function fromInput(array $input): self
    {
        $options = [];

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
            sort: $input['sort'] ?? 'newest',
        );
    }

    public function withoutBrands(): self
    {
        return new self([], $this->priceMin, $this->priceMax, $this->availableOnly, $this->options, $this->sort);
    }

    public function withoutPrice(): self
    {
        return new self($this->brandIds, null, null, $this->availableOnly, $this->options, $this->sort);
    }

    public function withoutOptions(): self
    {
        return new self($this->brandIds, $this->priceMin, $this->priceMax, $this->availableOnly, [], $this->sort);
    }
}
