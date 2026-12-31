<?php

namespace App\Http\Resources\Admin;

use App\Auth\Abilities;
use App\Models\Product;
use App\Services\ProductDisplayService;
use App\Support\ImageUrls;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Expects the query of ProductService::listQuery (counts, first image, single_variant_id).
 *
 * @mixin Product
 */
class AdminProductListItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $image = $this->images->first();

        return [
            'id' => $this->id,
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'model_number' => $this->model_number,
            'image' => $image ? ImageUrls::fromBase($image->path_base, $image->width, $image->height) : null,
            'category' => AdminRefResource::make($this->category)->resolve($request),
            'brand' => $this->brand ? AdminRefResource::make($this->brand)->resolve($request) : null,
            'display_retail_price' => $this->display_retail_price,
            // The wholesale price applied to the same variant (manual or the category's percentage),
            // for prices.manage only, like every wholesale field (SRS 6.1).
            $this->mergeWhen((bool) $request->user()?->can(Abilities::PRICES_MANAGE), fn () => [
                'display_wholesale_price' => $this->display_wholesale_price,
            ]),
            'is_visible' => $this->is_visible,
            'is_available' => $this->is_available,
            'coming_soon' => $this->coming_soon,
            'is_offer' => $this->is_offer,
            'stock_qty' => $this->stock_qty === null ? null : (int) $this->stock_qty,
            'is_publishable' => $this->is_publishable,
            'missing_requirements' => app(ProductDisplayService::class)->missingRequirements($this->resource),
            'single_variant_id' => (int) $this->active_variants_count === 1 ? $this->single_variant_id : null,
        ];
    }
}
