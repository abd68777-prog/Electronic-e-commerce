<?php

namespace App\Http\Resources\Store;

use App\Models\Category;
use Illuminate\Http\Request;

/**
 * CategoryPage: the category with its parent, breadcrumb (from the main category down to this
 * one), visible children and SEO.
 *
 * @mixin Category
 */
class CategoryPageResource extends CategorySummaryResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $parent = $this->parent ? CategorySummaryResource::make($this->parent)->resolve($request) : null;

        return [
            ...parent::toArray($request),
            'parent' => $parent,
            'breadcrumb' => array_values(array_filter([$parent, parent::toArray($request)])),
            'children' => CategorySummaryResource::collection($this->children)->resolve($request),
            'seo' => $this->seo(),
        ];
    }
}
