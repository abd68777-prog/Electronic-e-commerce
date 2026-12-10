<?php

namespace App\Http\Resources\Store;

use App\Http\Resources\Concerns\LocalizedName;
use App\Models\Product;
use App\Models\ProductImage;
use App\Services\ExchangeRateService;
use App\Services\PricingService;
use App\Support\ImageUrls;
use App\Support\StoreViewer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * ProductCard, priced from the display_* columns for the viewer (wholesale for an approved trader
 * only). Expects the relations of ProductListingService::withCardRelations().
 *
 * @mixin Product
 */
class ProductCardResource extends JsonResource
{
    use LocalizedName;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $image = $this->displayImage();

        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->localizedField(),
            'brand' => $this->brand?->is_visible ? BrandSummaryResource::make($this->brand)->resolve($request) : null,
            'image' => $image ? ImageUrls::fromBase($image->path_base, $image->width, $image->height) : null,
            ...app(ExchangeRateService::class)->withSyp(
                app(PricingService::class)->displayPriceFor($this->resource, StoreViewer::isApprovedTrader($request)),
                ['price', 'compare_at_price'],
            ),
            'is_available' => $this->is_available,
            'quick_add_variant_id' => isset($this->quick_add_variant_id) ? (int) $this->quick_add_variant_id : null,
        ];
    }

    /**
     * The image of the display variant's colour, else the first general image, else the first one.
     */
    private function displayImage(): ?ProductImage
    {
        $valueIds = $this->displayVariant?->values->modelKeys() ?? [];

        return $this->images->first(fn (ProductImage $image) => in_array($image->option_value_id, $valueIds, true))
            ?? $this->images->firstWhere('option_value_id', null)
            ?? $this->images->first();
    }
}
