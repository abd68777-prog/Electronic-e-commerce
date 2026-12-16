<?php

namespace App\Http\Resources\Admin;

use App\Models\Page;
use App\Support\ImageUrls;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * AdminPage: both languages, the content as stored (already sanitized).
 *
 * @mixin Page
 */
class AdminPageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'key' => $this->key->value,
            'title_ar' => $this->title_ar,
            'title_en' => $this->title_en,
            'content_ar' => (string) $this->content_ar,
            'content_en' => $this->content_en === '' ? null : $this->content_en,
            'image_path' => $this->image_path,
            'image' => ImageUrls::fromUpload($this->image_path),
            'is_visible' => $this->is_visible,
            'show_updated_at' => $this->show_updated_at,
            'seo_title_ar' => $this->seo_title_ar,
            'seo_title_en' => $this->seo_title_en,
            'seo_desc_ar' => $this->seo_desc_ar,
            'seo_desc_en' => $this->seo_desc_en,
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
            'updated_by' => $this->editor === null ? null : ['id' => $this->editor->id, 'name' => $this->editor->name],
        ];
    }
}
