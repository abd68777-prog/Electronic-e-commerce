<?php

namespace App\Http\Resources\Admin;

use App\Models\Testimonial;
use App\Support\ImageUrls;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * AdminTestimonial: the stored path plus its Image URLs.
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
        return [
            'id' => $this->id,
            'name' => $this->name,
            'text' => $this->text,
            'image_path' => $this->image_path,
            'is_active' => $this->is_active,
            'sort' => $this->sort,
            'image' => ImageUrls::fromUpload($this->image_path),
        ];
    }
}
