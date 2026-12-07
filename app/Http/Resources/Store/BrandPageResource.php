<?php

namespace App\Http\Resources\Store;

use App\Models\Brand;
use Illuminate\Http\Request;

/**
 * BrandPage.
 *
 * @mixin Brand
 */
class BrandPageResource extends BrandSummaryResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'seo' => $this->seo(),
        ];
    }
}
