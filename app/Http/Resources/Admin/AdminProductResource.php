<?php

namespace App\Http\Resources\Admin;

use App\Auth\Abilities;
use App\Models\Product;
use App\Services\ProductDisplayService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * AdminProductDetail. Without prices.manage the wholesale fields of the product and its
 * variants are dropped. Load it through ProductController::present().
 *
 * @mixin Product
 */
class AdminProductResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $canSeeWholesale = (bool) $request->user()?->can(Abilities::PRICES_MANAGE);

        return [
            'id' => $this->id,
            'category_id' => $this->category_id,
            'brand_id' => $this->brand_id,
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'slug' => $this->slug,
            'model_number' => $this->model_number,
            'video_url' => $this->video_url,
            'description_ar' => $this->description_ar,
            'description_en' => $this->description_en,
            'warranty_ar' => $this->warranty_ar,
            'warranty_en' => $this->warranty_en,
            'is_featured' => $this->is_featured,
            'featured_sort' => $this->featured_sort,
            'is_offer' => $this->is_offer,
            $this->mergeWhen($canSeeWholesale, fn () => [
                'wholesale_excluded' => $this->wholesale_excluded,
                'wholesale_min_qty' => $this->wholesale_min_qty,
            ]),
            'seo_title_ar' => $this->seo_title_ar,
            'seo_title_en' => $this->seo_title_en,
            'seo_desc_ar' => $this->seo_desc_ar,
            'seo_desc_en' => $this->seo_desc_en,
            'is_visible' => $this->is_visible,
            'is_available' => $this->is_available,
            'coming_soon' => $this->coming_soon,
            'is_publishable' => $this->is_publishable,
            'published_at' => $this->published_at?->toIso8601ZuluString(),
            'has_orders' => $this->orderItems()->exists(),
            'missing_requirements' => app(ProductDisplayService::class)->missingRequirements($this->resource),
            'category' => AdminRefResource::make($this->category)->resolve($request),
            'brand' => $this->brand ? AdminRefResource::make($this->brand)->resolve($request) : null,
            'option_types' => $this->optionTypes->map(fn ($type) => [
                'option_type_id' => $type->id,
                'position' => (int) $type->pivot->position,
                'value_ids' => $this->variants
                    ->flatMap(fn ($variant) => $variant->values)
                    ->where('option_type_id', $type->id)
                    ->pluck('id')
                    ->unique()
                    ->sort()
                    ->values()
                    ->all(),
            ])->all(),
            'variants' => AdminVariantResource::collection($this->variants)->resolve($request),
            'images' => AdminProductImageResource::collection($this->images)->resolve($request),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
        ];
    }
}
