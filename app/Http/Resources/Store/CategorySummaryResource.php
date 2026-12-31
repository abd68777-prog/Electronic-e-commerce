<?php

namespace App\Http\Resources\Store;

use App\Http\Resources\Concerns\LocalizedName;
use App\Models\Category;
use App\Support\ImageUrls;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * CategorySummary.
 *
 * @mixin Category
 */
class CategorySummaryResource extends JsonResource
{
    use LocalizedName;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->localizedField(),
            'image' => ImageUrls::fromUpload($this->image_path),
            'icon' => $this->icon,
        ];
    }
}
