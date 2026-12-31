<?php

namespace App\Http\Resources\Admin;

use App\Models\Testimonial;
use App\Support\ImageUrls;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * AdminTestimonial: the stored path plus its Image URLs, and the chosen product even while the
 * store hides it. Load it through TestimonialService.
 *
 * @mixin Testimonial
 */
class AdminTestimonialResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $product = $this->product;
        $image = $product?->displayImage();

        return [
            'id' => $this->id,
            'name' => $this->name,
            'city' => $this->city,
            'text' => $this->text,
            'image_path' => $this->image_path,
            'product_id' => $this->product_id,
            'is_active' => $this->is_active,
            'sort' => $this->sort,
            'image' => ImageUrls::fromUpload($this->image_path),
            'product' => $product ? [
                'id' => $product->id,
                'name' => $product->localized('name'),
                'image' => $image ? ImageUrls::fromBase($image->path_base, $image->width, $image->height) : null,
            ] : null,
        ];
    }
}
