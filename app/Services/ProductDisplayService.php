<?php

namespace App\Services;

use App\Enums\VariantStatus;
use App\Models\Product;
use App\Models\Variant;
use App\Services\Storefront\RevalidateBuffer;
use App\Support\SearchNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of a product's derived columns: display variant and prices, availability,
 * publishability, first publication time and search text. Call recompute() after any change to
 * the product, its variants or its images. Images still processing do not count. It also takes
 * coming_soon off a product that is available (again), so it never stays for the next time (REQ22).
 */
class ProductDisplayService
{
    public const MISSING_NAME = 'name_ar';

    public const MISSING_CATEGORY = 'category';

    public const MISSING_IMAGE = 'image';

    public const MISSING_PRICED_VARIANT = 'priced_variant';

    public function __construct(private readonly PricingService $pricing) {}

    public function recompute(Product $product): void
    {
        $priced = $this->pricedVariants($product);

        // The display variant is the product's face: the first available one, else the first.
        $display = $priced->firstWhere('is_available', true) ?? $priced->first();
        $display?->setRelation('product', $product);

        $available = $priced->contains('is_available', true);

        $product->forceFill([
            'display_variant_id' => $display?->id,
            'display_retail_price' => $display?->retail_price,
            'display_compare_at_price' => $display?->compare_at_price,
            'display_wholesale_price' => $display ? $this->pricing->wholesaleFor($display) : null,
            'is_available' => $available,
            'coming_soon' => $product->coming_soon && ! $available,
            'is_publishable' => $this->missingFor($product, $product->images()->processed()->exists(), $priced->isNotEmpty()) === [],
            'search_text' => $this->searchText($product),
        ]);

        if ($product->published_at === null && $product->is_visible && $product->is_publishable) {
            $product->published_at = now();
        }

        $product->saveQuietly();

        app(RevalidateBuffer::class)->product($product);
    }

    /**
     * The normalized text the store searches: both names, the model number, the brand's and the
     * category's (and its parent's) names, and the names of the values its active variants use.
     * Rebuilt by recompute(), and by refreshSearchText() for every affected product when a brand,
     * category or option value is renamed (RecomputeBrandProducts, RecomputeCategoryProducts,
     * RecomputeOptionValueProducts).
     */
    public function searchText(Product $product): string
    {
        $product->load(['brand', 'category.parent']);

        return $this->composeSearchText($product, $this->activeValueNames([$product->id])->get($product->id, collect()));
    }

    /**
     * Rebuilds only the search text of many products, 200 at a time with a fixed number of queries
     * per chunk: a rename changes nothing else.
     *
     * @param  Builder<Product>  $products
     */
    public function refreshSearchText(Builder $products): void
    {
        $products->with(['brand', 'category.parent'])->chunkById(200, function (Collection $chunk): void {
            $values = $this->activeValueNames($chunk->modelKeys());
            $cases = [];
            $bindings = [];

            foreach ($chunk as $product) {
                $cases[] = 'WHEN ? THEN ?';
                array_push($bindings, $product->id, $this->composeSearchText($product, $values->get($product->id, collect())));
            }

            DB::update(
                'UPDATE products SET search_text = CASE id '.implode(' ', $cases).' END, updated_at = ? WHERE id IN ('.implode(',', array_fill(0, $chunk->count(), '?')).')',
                [...$bindings, now(), ...$chunk->modelKeys()],
            );

            // Renamed brands, categories and option values show on these product pages.
            app(RevalidateBuffer::class)->productPages($chunk->modelKeys());
        });
    }

    /**
     * The names of the option values the products' active variants use, per product id, in value order.
     *
     * @param  list<int>  $productIds
     * @return SupportCollection<int, SupportCollection<int, object{label_ar: string, label_en: ?string}>>
     */
    private function activeValueNames(array $productIds): SupportCollection
    {
        return DB::table('variant_values')
            ->join('variants', 'variants.id', '=', 'variant_values.variant_id')
            ->join('option_values', 'option_values.id', '=', 'variant_values.option_value_id')
            ->whereIn('variants.product_id', $productIds)
            ->where('variants.status', VariantStatus::Active->value)
            ->distinct()
            ->orderBy('option_values.id')
            ->get(['variants.product_id', 'option_values.id', 'option_values.label_ar', 'option_values.label_en'])
            ->groupBy('product_id');
    }

    /**
     * @param  SupportCollection<int, object{label_ar: string, label_en: ?string}>  $values
     */
    private function composeSearchText(Product $product, SupportCollection $values): string
    {
        $parts = [
            $product->name_ar, $product->name_en, $product->model_number,
            $product->brand?->name_ar, $product->brand?->name_en,
            $product->category?->name_ar, $product->category?->name_en,
            $product->category?->parent?->name_ar, $product->category?->parent?->name_en,
            ...$values->flatMap(fn (object $value) => [$value->label_ar, $value->label_en])->all(),
        ];

        $words = explode(' ', SearchNormalizer::normalize(implode(' ', array_filter($parts, fn ($part) => filled($part)))));

        return implode(' ', array_unique($words));
    }

    /**
     * The publishing requirements the product still misses, in a fixed order. Uses images_count
     * and priced_variants_count when the query loaded them (see ProductService::listQuery).
     *
     * @return list<string>
     */
    public function missingRequirements(Product $product): array
    {
        $hasImage = $product->getAttribute('images_count') !== null
            ? $product->getAttribute('images_count') > 0
            : $product->images()->processed()->exists();
        $hasPricedVariant = $product->getAttribute('priced_variants_count') !== null
            ? $product->getAttribute('priced_variants_count') > 0
            : $this->pricedVariants($product)->isNotEmpty();

        return $this->missingFor($product, $hasImage, $hasPricedVariant);
    }

    /**
     * @return list<string>
     */
    private function missingFor(Product $product, bool $hasImage, bool $hasPricedVariant): array
    {
        return array_values(array_filter([
            trim((string) $product->name_ar) === '' ? self::MISSING_NAME : null,
            $product->category_id === null ? self::MISSING_CATEGORY : null,
            $hasImage ? null : self::MISSING_IMAGE,
            $hasPricedVariant ? null : self::MISSING_PRICED_VARIANT,
        ]));
    }

    /**
     * Active variants with a retail price, in their order. Archived and unpriced ones never count.
     *
     * @return Collection<int, Variant>
     */
    private function pricedVariants(Product $product): Collection
    {
        return $product->variants()
            ->where('status', VariantStatus::Active)
            ->whereNotNull('retail_price')
            ->orderBy('sort')
            ->orderBy('id')
            ->get();
    }
}
