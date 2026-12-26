<?php

namespace App\Http\Resources\Store;

use App\Http\Resources\Concerns\LocalizedName;
use App\Models\Brand;
use App\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Facets. Wraps the array of ProductListingService::facets().
 */
class FacetsResource extends JsonResource
{
    use LocalizedName;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'categories' => $this->when(isset($this->resource['categories']), fn (): array => $this->resource['categories']
                ->map(fn (Category $category): array => [
                    'id' => $category->id,
                    'slug' => $category->slug,
                    'name' => $this->localized($category->name_ar, $category->name_en),
                    'count' => (int) $category->getAttribute('products_count'),
                ])->values()->all()),
            'brands' => $this->resource['brands']->map(fn (Brand $brand) => [
                ...BrandSummaryResource::make($brand)->resolve($request),
                'count' => (int) $brand->getAttribute('products_count'),
            ])->values()->all(),
            'price' => $this->resource['price'],
            'options' => array_map(fn (array $facet) => [
                'type_id' => $facet['type']->id,
                'name' => $this->localized($facet['type']->name_ar, $facet['type']->name_en),
                'display' => $facet['type']->display->value,
                'values' => array_map(fn (array $entry) => [
                    'id' => $entry['value']->id,
                    'name' => $this->localized($entry['value']->label_ar, $entry['value']->label_en),
                    'color_hex' => $entry['value']->color_hex,
                    'count' => $entry['count'],
                ], $facet['values']),
            ], $this->resource['options']),
        ];
    }
}
