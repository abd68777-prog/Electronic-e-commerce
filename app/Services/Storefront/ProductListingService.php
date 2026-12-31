<?php

namespace App\Services\Storefront;

use App\Enums\VariantStatus;
use App\Models\Brand;
use App\Models\Category;
use App\Models\OptionType;
use App\Models\OptionValue;
use App\Models\Product;
use App\Services\PricingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Store product listings (category and brand pages): filters, sorting and facets. Prices come
 * from the precomputed display_* columns, the wholesale ones for an approved trader only.
 *
 * Option filters work per variant: opt[1][]=black&opt[2][]=128 keeps a product only when one of
 * its active variants is black and 128GB. Values of one type are ORed, types are ANDed.
 */
class ProductListingService
{
    public function __construct(private readonly PricingService $pricing, private readonly BestSellers $bestSellers) {}

    /**
     * The products of a category page: the category's own and, for a main category, its children's.
     *
     * @return Builder<Product>
     */
    public function forCategory(Category $category): Builder
    {
        $ids = $category->children()->pluck('id')->push($category->id)->all();

        return Product::query()->visibleInStore()->whereIn('products.category_id', $ids);
    }

    /**
     * @return Builder<Product>
     */
    public function forBrand(Brand $brand, ?string $category = null): Builder
    {
        $scope = $category === null
            ? Product::query()->visibleInStore()
            : $this->forCategory(Category::query()->where(ctype_digit($category) ? 'id' : 'slug', $category)->firstOrFail());

        return $scope->where('products.brand_id', $brand->id);
    }

    /**
     * Count direct products and roll each child's count up to its main category.
     *
     * @return Collection<int, Category>
     */
    public function categoryFacet(Brand $brand, ProductFilters $filters, bool $approvedTrader): Collection
    {
        $groups = $this->filtered($this->forBrand($brand), $filters, $approvedTrader)
            ->join('categories', 'categories.id', '=', 'products.category_id')
            ->groupBy('products.category_id', 'categories.parent_id')
            ->selectRaw('products.category_id, categories.parent_id, COUNT(*) as products_count')
            ->toBase()->get();

        $counts = [];
        foreach ($groups as $group) {
            foreach (array_filter([$group->category_id, $group->parent_id]) as $id) {
                $counts[$id] = ($counts[$id] ?? 0) + $group->products_count;
            }
        }

        return Category::query()->whereKey(array_keys($counts))->orderBy('sort')->orderBy('id')->get()
            ->each(fn (Category $category) => $category->setAttribute('products_count', $counts[$category->id]));
    }

    /**
     * The eager loads and computed columns a ProductCard needs.
     *
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function withCardRelations(Builder $query): Builder
    {
        // quick_add_variant_id: the only active variant with a retail price, when it is available.
        $quickAdd = DB::table('variants')
            ->selectRaw('case when count(*) = 1 then max(case when variants.is_available = 1 then variants.id end) end')
            ->whereColumn('variants.product_id', 'products.id')
            ->where('variants.status', VariantStatus::Active->value)
            ->whereNotNull('variants.retail_price');

        return $query->addSelect(['quick_add_variant_id' => $quickAdd])->with([
            'brand',
            'images' => fn ($images) => $images->processed(),
            'displayVariant.values',
        ]);
    }

    /**
     * Available products first, then by the requested sort (relevance needs $relevance, for search).
     *
     * @param  Builder<Product>  $scope
     * @return LengthAwarePaginator<int, Product>
     */
    public function paginate(Builder $scope, ProductFilters $filters, bool $approvedTrader, int $perPage, ?Relevance $relevance = null): LengthAwarePaginator
    {
        $price = $this->pricing->displayPriceColumn($approvedTrader);
        $query = $this->filtered($scope, $filters, $approvedTrader)->orderByDesc('products.is_available');

        match ($filters->sort) {
            'price_asc' => $query->orderByRaw("{$price} asc"),
            'price_desc' => $query->orderByRaw("{$price} desc"),
            ProductFilters::BEST_SELLERS_SORT => $this->bestSellers->order($query),
            'relevance' => $relevance?->orderBy($query)->orderByDesc('products.published_at'),
            default => $query->orderByDesc('products.published_at'),
        };

        return $this->withCardRelations($query->orderByDesc('products.id'))->paginate($perPage);
    }

    /**
     * Each facet is counted with every filter except its own: choosing a brand keeps the other
     * brands listed, and choosing a value keeps the other values of its type.
     *
     * @param  Builder<Product>  $scope
     * @return array{
     *     brands: Collection<int, Brand>,
     *     price: array{min: ?string, max: ?string},
     *     options: list<array{type: OptionType, values: list<array{value: OptionValue, count: int}>}>
     * }
     */
    public function facets(Builder $scope, ProductFilters $filters, bool $approvedTrader): array
    {
        return [
            'brands' => $this->brandFacet($scope, $filters, $approvedTrader),
            'price' => $this->priceFacet($scope, $filters, $approvedTrader),
            'options' => $this->optionFacets($scope, $filters, $approvedTrader),
        ];
    }

    /**
     * @param  Builder<Product>  $scope
     * @return Builder<Product>
     */
    private function filtered(Builder $scope, ProductFilters $filters, bool $approvedTrader): Builder
    {
        $query = $scope->clone();
        $price = $this->pricing->displayPriceColumn($approvedTrader);

        if ($filters->brandIds !== []) {
            $query->whereIn('products.brand_id', $filters->brandIds);
        }

        if ($filters->priceMin !== null) {
            $query->whereRaw("{$price} >= ?", [$filters->priceMin]);
        }

        if ($filters->priceMax !== null) {
            $query->whereRaw("{$price} <= ?", [$filters->priceMax]);
        }

        if ($filters->availableOnly) {
            $query->where('products.is_available', true);
        }

        if ($filters->offersOnly) {
            $query->where('products.is_offer', true);
        }

        if ($filters->bestSellersOnly) {
            $this->bestSellers->filter($query);
        }

        if ($filters->options !== []) {
            $query->whereExists(function (QueryBuilder $variants) use ($filters): void {
                $variants->selectRaw('1')
                    ->from('variants')
                    ->whereColumn('variants.product_id', 'products.id')
                    ->where('variants.status', VariantStatus::Active->value);
                $this->variantMatches($variants, $filters->options);
            });
        }

        return $query;
    }

    /**
     * Restricts a query on `variants` to the variants that carry one of the chosen values of each type.
     *
     * @param  array<int, list<int>>  $options
     */
    private function variantMatches(QueryBuilder $variants, array $options): void
    {
        foreach ($options as $typeId => $valueIds) {
            $variants->whereExists(fn (QueryBuilder $values) => $values->selectRaw('1')
                ->from('variant_values as chosen')
                ->join('option_values as chosen_value', 'chosen_value.id', '=', 'chosen.option_value_id')
                ->whereColumn('chosen.variant_id', 'variants.id')
                ->where('chosen_value.option_type_id', $typeId)
                ->whereIn('chosen.option_value_id', $valueIds));
        }
    }

    /**
     * @param  Builder<Product>  $scope
     * @return Collection<int, Brand>
     */
    private function brandFacet(Builder $scope, ProductFilters $filters, bool $approvedTrader): Collection
    {
        $counts = $this->filtered($scope, $filters->withoutBrands(), $approvedTrader)
            ->toBase()
            ->whereNotNull('products.brand_id')
            ->groupBy('products.brand_id')
            ->selectRaw('products.brand_id, COUNT(*) as products_count')
            ->pluck('products_count', 'brand_id');

        return Brand::query()
            ->whereKey($counts->keys()->all())
            ->where('is_visible', true)
            ->orderBy('sort')
            ->orderBy('id')
            ->get()
            ->each(fn (Brand $brand) => $brand->setAttribute('products_count', (int) $counts[$brand->id]));
    }

    /**
     * @param  Builder<Product>  $scope
     * @return array{min: ?string, max: ?string}
     */
    private function priceFacet(Builder $scope, ProductFilters $filters, bool $approvedTrader): array
    {
        $price = $this->pricing->displayPriceColumn($approvedTrader);
        $row = $this->filtered($scope, $filters->withoutPrice(), $approvedTrader)
            ->toBase()
            ->selectRaw("MIN({$price}) as min_price, MAX({$price}) as max_price")
            ->first();

        return [
            'min' => $row?->min_price !== null ? (string) $row->min_price : null,
            'max' => $row?->max_price !== null ? (string) $row->max_price : null,
        ];
    }

    /**
     * @param  Builder<Product>  $scope
     * @return list<array{type: OptionType, values: list<array{value: OptionValue, count: int}>}>
     */
    private function optionFacets(Builder $scope, ProductFilters $filters, bool $approvedTrader): array
    {
        $productIds = $this->filtered($scope, $filters->withoutOptions(), $approvedTrader)->select('products.id');

        // Types without a choice are counted under every choice; a chosen type under the others only.
        $counts = $this->valueCounts($productIds, $filters->options, null)
            ->filter(fn (object $row) => ! isset($filters->options[$row->option_type_id]));

        foreach (array_keys($filters->options) as $typeId) {
            $others = array_diff_key($filters->options, [$typeId => true]);
            $counts = $counts->merge($this->valueCounts($productIds, $others, $typeId));
        }

        $counts = $counts->keyBy('value_id');

        $values = OptionValue::query()
            ->with('optionType')
            ->whereKey($counts->keys()->all())
            ->orderBy('sort')
            ->orderBy('id')
            ->get();

        return $values->groupBy('option_type_id')
            ->map(fn (Collection $group) => [
                'type' => $group->first()->optionType,
                'values' => $group->map(fn (OptionValue $value) => [
                    'value' => $value,
                    'count' => (int) $counts[$value->id]->products_count,
                ])->values()->all(),
            ])
            ->sortBy(fn (array $facet) => [$facet['type']->sort, $facet['type']->id])
            ->values()
            ->all();
    }

    /**
     * Products per option value, counting only active variants that match $selections.
     *
     * @param  Builder<Product>  $productIds
     * @param  array<int, list<int>>  $selections
     * @return \Illuminate\Support\Collection<int, object{value_id: int, option_type_id: int, products_count: int}>
     */
    private function valueCounts(Builder $productIds, array $selections, ?int $onlyType): \Illuminate\Support\Collection
    {
        $query = DB::table('variant_values')
            ->join('variants', 'variants.id', '=', 'variant_values.variant_id')
            ->join('option_values', 'option_values.id', '=', 'variant_values.option_value_id')
            ->where('variants.status', VariantStatus::Active->value)
            ->whereIn('variants.product_id', $productIds->clone())
            ->when($onlyType !== null, fn (QueryBuilder $query) => $query->where('option_values.option_type_id', $onlyType))
            ->groupBy('variant_values.option_value_id', 'option_values.option_type_id')
            ->selectRaw('variant_values.option_value_id as value_id, option_values.option_type_id, COUNT(DISTINCT variants.product_id) as products_count');

        $this->variantMatches($query, $selections);

        return $query->get();
    }
}
