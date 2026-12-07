<?php

namespace App\Http\Resources\Admin;

use App\Models\Brand;
use App\Support\ImageUrls;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Brand
 */
class AdminBrandResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'slug' => $this->slug,
            'sort' => $this->sort,
            'is_visible' => $this->is_visible,
            'logo_path' => $this->logo_path,
            'logo' => ImageUrls::fromUpload($this->logo_path),
            'seo_title_ar' => $this->seo_title_ar,
            'seo_title_en' => $this->seo_title_en,
            'seo_desc_ar' => $this->seo_desc_ar,
            'seo_desc_en' => $this->seo_desc_en,
            'products_count' => (int) $this->products_count,
        ];
    }
}
