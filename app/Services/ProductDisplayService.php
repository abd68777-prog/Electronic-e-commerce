<?php

namespace App\Services;

use App\Enums\VariantStatus;
use App\Models\OptionValue;
use App\Models\Product;
use App\Models\Variant;
use App\Support\SearchNormalizer;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of a product's derived columns: display variant and prices, availability,
 * publishability, first publication time and search text. Call recompute() after any change to
 * the product, its variants or its images. Images still processing do not count.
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

        $product->forceFill([
            'display_variant_id' => $display?->id,
            'display_retail_price' => $display?->retail_price,
            'display_compare_at_price' => $display?->compare_at_price,
            'display_wholesale_price' => $display ? $this->pricing->wholesaleFor($display) : null,
            'is_available' => $priced->contains('is_available', true),
            'is_publishable' => $this->missingFor($product, $product->images()->processed()->exists(), $priced->isNotEmpty()) === [],
            'search_text' => $this->searchText($product),
        ]);

        if ($product->published_at === null && $product->is_visible && $product->is_publishable) {
            $product->published_at = now();
        }

        $product->saveQuietly();

        // TODO(T29): invalidate the store cache tags product:{id}, category:{id} (and its parent),
        // brand:{id}, and home when the product is featured or among the latest 12.
    }

    /**
     * The normalized text the store searches: both names, the model number, the brand's and the
     * category's (and its parent's) names, and the names of the values its active variants use.
     * Rebuilt by recompute(), and for every affected product when a brand, category or option
     * value is renamed (RecomputeBrandProducts, RecomputeCategoryProducts, RecomputeOptionValueProducts).
     */
    public function searchText(Product $product): string
    {
        $product->load(['brand', 'category.parent']);

        $values = OptionValue::query()
            ->whereIn('id', DB::table('variant_values')
                ->join('variants', 'variants.id', '=', 'variant_values.variant_id')
                ->where('variants.product_id', $product->id)
                ->where('variants.status', VariantStatus::Active->value)
                ->select('variant_values.option_value_id'))
            ->orderBy('id')
            ->get(['name_ar', 'name_en']);

        $parts = [
            $product->name_ar, $product->name_en, $product->model_number,
            $product->brand?->name_ar, $product->brand?->name_en,
            $product->category?->name_ar, $product->category?->name_en,
            $product->category?->parent?->name_ar, $product->category?->parent?->name_en,
            ...$values->flatMap(fn (OptionValue $value) => [$value->name_ar, $value->name_en])->all(),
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
