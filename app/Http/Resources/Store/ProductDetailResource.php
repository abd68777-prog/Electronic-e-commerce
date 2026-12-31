<?php

namespace App\Http\Resources\Store;

use App\Http\Resources\Concerns\LocalizedName;
use App\Models\OptionType;
use App\Models\OptionValue;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\Variant;
use App\Services\ExchangeRateService;
use App\Services\PricingService;
use App\Support\ImageUrls;
use App\Support\StoreViewer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * ProductDetail. Expects the relations loaded by CatalogPageService::product() and the `similar`
 * relation. Only active variants with a retail price are sent; wholesale_min_qty and wholesale
 * prices only to an approved trader.
 *
 * @mixin Product
 */
class ProductDetailResource extends JsonResource
{
    use LocalizedName;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $approvedTrader = StoreViewer::isApprovedTrader($request);
        $positions = $this->optionTypes->mapWithKeys(fn (OptionType $type) => [$type->id => (int) $type->pivot->position])->all();
        $variants = $this->activeVariants->each(fn (Variant $variant) => $variant->setRelation('product', $this->resource));
        $category = $this->category;

        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->localizedField(),
            'model_number' => $this->model_number,
            'video_url' => $this->video_url,
            'brand' => $this->brand?->is_visible ? BrandSummaryResource::make($this->brand)->resolve($request) : null,
            'category' => [
                ...CategorySummaryResource::make($category)->resolve($request),
                'parent' => $category->parent ? CategorySummaryResource::make($category->parent)->resolve($request) : null,
            ],
            'description_html' => $this->localizedField('description'),
            'warranty' => $this->localizedField('warranty'),
            $this->mergeWhen($approvedTrader, fn () => [
                'wholesale_min_qty' => app(PricingService::class)->minQtyFor($this->resource),
            ]),
            'option_types' => $this->optionTypeViews($variants->all(), $positions),
            'variants' => $variants->map(fn (Variant $variant) => $this->variantView($variant, $positions, $approvedTrader))->values()->all(),
            'display_variant_id' => $this->display_variant_id,
            'images' => $this->images->map(fn (ProductImage $image) => [
                'id' => $image->id,
                ...ImageUrls::fromBase($image->path_base, $image->width, $image->height),
                'option_value_ids' => $image->valueIds(),
                // Deprecated (REQ15): the value when there is exactly one.
                'option_value_id' => count($image->valueIds()) === 1 ? $image->valueIds()[0] : null,
            ])->values()->all(),
            'is_available' => $this->is_available,
            'coming_soon' => $this->isComingSoon(),
            'similar' => ProductCardResource::collection($this->similar)->resolve($request),
            'seo' => $this->seo(),
        ];
    }

    /**
     * The product's option types by position, each with the values its sent variants use.
     *
     * @param  list<Variant>  $variants
     * @param  array<int, int>  $positions
     * @return list<array<string, mixed>>
     */
    private function optionTypeViews(array $variants, array $positions): array
    {
        $used = collect($variants)->flatMap(fn (Variant $variant) => $variant->values)->unique('id');

        return $this->optionTypes->map(fn (OptionType $type) => [
            'id' => $type->id,
            'name' => $this->localized($type->name_ar, $type->name_en),
            'display' => $type->display->value,
            'has_images' => $type->has_images,
            'position' => $positions[$type->id],
            'values' => $used->where('option_type_id', $type->id)
                ->sortBy(fn (OptionValue $value) => [$value->sort, $value->id])
                ->map(fn (OptionValue $value) => [
                    'id' => $value->id,
                    'name' => $this->localized($value->label_ar, $value->label_en),
                    'color_hex' => $value->color_hex,
                ])->values()->all(),
        ])->values()->all();
    }

    /**
     * @param  array<int, int>  $positions
     * @return array<string, mixed>
     */
    private function variantView(Variant $variant, array $positions, bool $approvedTrader): array
    {
        $values = $variant->values->sortBy(fn (OptionValue $value) => [$positions[$value->option_type_id] ?? PHP_INT_MAX, $value->option_type_id])->values();
        $price = app(PricingService::class)->priceForVariant($variant, $approvedTrader);
        unset($price['wholesale_min_qty']);
        $price = app(ExchangeRateService::class)->withSyp($price, ['price', 'compare_at_price']);

        return [
            'id' => $variant->id,
            'value_ids' => $values->modelKeys(),
            'label' => $values->isEmpty()
                ? __('catalog.default_variant')
                : $values->map(fn (OptionValue $value) => $this->localized($value->label_ar, $value->label_en))->implode(' / '),
            ...$price,
            'is_available' => $variant->is_available,
        ];
    }
}
