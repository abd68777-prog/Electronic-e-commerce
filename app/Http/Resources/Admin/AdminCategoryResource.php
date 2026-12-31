<?php

namespace App\Http\Resources\Admin;

use App\Auth\Abilities;
use App\Models\Category;
use App\Support\ImageUrls;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The wholesale fields are shown only to users with prices.manage.
 *
 * @mixin Category
 */
class AdminCategoryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'parent_id' => $this->parent_id,
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'slug' => $this->slug,
            'sort' => $this->sort,
            'is_visible' => $this->is_visible,
            'image_path' => $this->image_path,
            'image' => ImageUrls::fromUpload($this->image_path),
            'icon' => $this->icon,
            $this->mergeWhen((bool) $request->user()?->can(Abilities::PRICES_MANAGE), fn () => [
                'wholesale_discount_pct' => $this->wholesale_discount_pct,
                'wholesale_min_qty' => $this->wholesale_min_qty,
                'wholesale_from_pct_count' => (int) $this->wholesale_from_pct_count,
            ]),
            'seo_title_ar' => $this->seo_title_ar,
            'seo_title_en' => $this->seo_title_en,
            'seo_desc_ar' => $this->seo_desc_ar,
            'seo_desc_en' => $this->seo_desc_en,
            'products_count' => (int) $this->products_count,
            'children' => self::collection($this->whenLoaded('children')),
        ];
    }
}
