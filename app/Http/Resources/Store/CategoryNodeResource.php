<?php

namespace App\Http\Resources\Store;

use App\Models\Category;
use Illuminate\Http\Request;

/**
 * CategoryNode: a main category with its visible children (loaded by the service).
 *
 * @mixin Category
 */
class CategoryNodeResource extends CategorySummaryResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'children' => CategorySummaryResource::collection($this->children)->resolve($request),
        ];
    }
}
