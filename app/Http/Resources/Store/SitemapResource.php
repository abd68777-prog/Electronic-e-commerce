<?php

namespace App\Http\Resources\Store;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Sitemap. Wraps the array of ContentService::sitemap(), already in the contract's shape.
 */
class SitemapResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'products' => $this->resource['products'],
            'categories' => $this->resource['categories'],
            'brands' => $this->resource['brands'],
            'pages' => $this->resource['pages'],
        ];
    }
}
