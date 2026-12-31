<?php

namespace App\Http\Resources\Store;

use App\Models\Testimonial;
use App\Support\ImageUrls;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Testimonial. Expects the product of TestimonialService::forHome(): loaded only when the store
 * shows it. No price is ever sent here.
 *
 * @mixin Testimonial
 */
class TestimonialResource extends JsonResource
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
            'image' => ImageUrls::fromUpload($this->image_path),
            'product' => $product ? [
                'slug' => $product->slug,
                'name' => $product->localized('name'),
                'image' => $image ? ImageUrls::fromBase($image->path_base, $image->width, $image->height) : null,
            ] : null,
        ];
    }
}
