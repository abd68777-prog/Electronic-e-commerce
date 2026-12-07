<?php

namespace App\Http\Resources\Admin;

use App\Models\ProductImage;
use App\Support\ImageUrls;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * AdminProductImage. While ProcessProductImage has not made the WebP sizes, processing is true
 * and image is null.
 *
 * @mixin ProductImage
 */
class AdminProductImageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'option_value_id' => $this->option_value_id,
            'sort' => $this->sort,
            'processing' => $this->isProcessing(),
            'image' => $this->isProcessing() ? null : ImageUrls::fromBase($this->path_base, $this->width, $this->height),
        ];
    }
}
