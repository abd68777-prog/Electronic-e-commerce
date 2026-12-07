<?php

namespace App\Http\Resources\Admin;

use App\Models\ProductImage;
use App\Support\ImageUrls;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * AdminProductImage. Processing state arrives with T12; until then every image is processed.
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
            'processing' => false,
            'image' => ImageUrls::fromBase($this->path_base, $this->width, $this->height),
        ];
    }
}
