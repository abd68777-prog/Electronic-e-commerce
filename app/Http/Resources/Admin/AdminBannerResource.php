<?php

namespace App\Http\Resources\Admin;

use App\Models\Banner;
use App\Support\ImageUrls;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * AdminBanner: the stored paths plus their Image URLs.
 *
 * @mixin Banner
 */
class AdminBannerResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'image_desktop_ar' => $this->image_desktop_ar,
            'image_mobile_ar' => $this->image_mobile_ar,
            'image_desktop_en' => $this->image_desktop_en,
            'image_mobile_en' => $this->image_mobile_en,
            'alt_ar' => $this->alt_ar,
            'alt_en' => $this->alt_en,
            'link_type' => $this->link_type->value,
            'link_target' => $this->link_target,
            'is_active' => $this->is_active,
            'starts_at' => $this->starts_at?->toIso8601ZuluString(),
            'ends_at' => $this->ends_at?->toIso8601ZuluString(),
            'sort' => $this->sort,
            'images' => [
                'desktop_ar' => ImageUrls::fromUpload($this->image_desktop_ar),
                'mobile_ar' => ImageUrls::fromUpload($this->image_mobile_ar),
                'desktop_en' => ImageUrls::fromUpload($this->image_desktop_en),
                'mobile_en' => ImageUrls::fromUpload($this->image_mobile_en),
            ],
        ];
    }
}
