<?php

namespace App\Http\Resources\Store;

use App\Http\Resources\Concerns\LocalizedName;
use App\Models\Page;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * StaticPage. content_html is stored already sanitized (HtmlSanitizer, T12).
 *
 * @mixin Page
 */
class StaticPageResource extends JsonResource
{
    use LocalizedName;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'key' => $this->key->value,
            'title' => $this->localizedField('title'),
            'content_html' => $this->localizedField('content') ?? '',
            'seo' => $this->seo(),
        ];
    }
}
