<?php

namespace App\Http\Resources\Store;

use App\Models\Banner;
use App\Support\ImageUrls;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Banner: the images of the request language (Arabic when there is no English one) and the
 * resolved link. Wraps array{banner: Banner, link: array} from CatalogPageService::home().
 */
class BannerResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Banner $banner */
        $banner = $this->resource['banner'];
        $english = app()->getLocale() === 'en';

        return [
            'id' => $banner->id,
            'image_desktop' => ImageUrls::fromUpload(($english ? $banner->image_desktop_en : null) ?: $banner->image_desktop_ar),
            'image_mobile' => ImageUrls::fromUpload(($english ? $banner->image_mobile_en : null) ?: $banner->image_mobile_ar),
            'alt' => ($english ? $banner->alt_en : null) ?: $banner->alt_ar,
            'link' => $this->resource['link'],
        ];
    }
}
