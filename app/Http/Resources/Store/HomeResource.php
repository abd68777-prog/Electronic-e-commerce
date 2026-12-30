<?php

namespace App\Http\Resources\Store;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Home. Wraps the array of CatalogPageService::home().
 */
class HomeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'banners' => BannerResource::collection($this->resource['banners'])->resolve($request),
            'categories' => CategorySummaryResource::collection($this->resource['categories'])->resolve($request),
            'brands' => BrandSummaryResource::collection($this->resource['brands'])->resolve($request),
            'featured' => ProductCardResource::collection($this->resource['featured'])->resolve($request),
            'latest' => ProductCardResource::collection($this->resource['latest'])->resolve($request),
            'offers' => ProductCardResource::collection($this->resource['offers'])->resolve($request),
            'best_sellers' => ProductCardResource::collection($this->resource['best_sellers'])->resolve($request),
            'category_sections' => array_map(fn (array $section) => [
                'category' => CategorySummaryResource::make($section['category'])->resolve($request),
                'products' => ProductCardResource::collection($section['products'])->resolve($request),
            ], $this->resource['category_sections']),
            'testimonials' => TestimonialResource::collection($this->resource['testimonials'])->resolve($request),
        ];
    }
}
